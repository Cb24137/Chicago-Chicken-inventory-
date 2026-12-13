<?php

namespace App\Services\Health;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Availability checks. Three different things, kept apart on purpose:
 *
 *  - Ping/echo (database()): the application sends one query to MySQL and
 *    waits for the answer. Used by /up and `php artisan health:check`.
 *  - Heartbeat (recordHeartbeat(), heartbeat()): every minute the scheduler
 *    runs `php artisan health:heartbeat`, which writes a timestamp and the
 *    database result to a file. A missing or old timestamp means the
 *    scheduled job (or the server running it) has stopped.
 *  - Process monitoring (processes()): asks the operating system whether
 *    the MySQL server process is running, independently of the application.
 *    This only detects and reports; nothing is restarted automatically.
 *
 * Results never contain error messages or connection settings, so they are
 * safe to show on a public health page. Details go to the application log.
 */
class SystemHealth
{
    // Ping/echo: ['ok' => bool, 'milliseconds' => float]
    public function database(): array
    {
        $started = microtime(true);

        try {
            $ok = (int) (DB::selectOne('SELECT 1 AS echo')->echo ?? 0) === 1;
        } catch (Throwable $e) {
            Log::warning('Health check: the database did not answer.', ['exception' => $e]);
            $ok = false;
        }

        return ['ok' => $ok, 'milliseconds' => round((microtime(true) - $started) * 1000, 1)];
    }

    // Send a heartbeat: record that the scheduled job ran, and whether the
    // database answered at that moment
    public function recordHeartbeat(): array
    {
        $database = $this->database();

        $beat = [
            'beat_at' => now()->toIso8601String(),
            'database_ok' => $database['ok'],
            'database_milliseconds' => $database['milliseconds'],
        ];

        Storage::disk('local')->put(config('health.heartbeat.file'), json_encode($beat));

        return $beat;
    }

    /**
     * The latest heartbeat. Status:
     *  - ok: recent, and the database answered;
     *  - failing: recent, but the database did not answer;
     *  - delayed: older than health.heartbeat.max_age_seconds;
     *  - missing: never recorded (or unreadable).
     *
     * @return array{status: string, beat_at: ?string, age_seconds: ?int}
     */
    public function heartbeat(): array
    {
        $disk = Storage::disk('local');
        $file = config('health.heartbeat.file');
        $beat = $disk->exists($file) ? json_decode((string) $disk->get($file), true) : null;

        if (! is_array($beat) || ! is_string($beat['beat_at'] ?? null)) {
            return ['status' => 'missing', 'beat_at' => null, 'age_seconds' => null];
        }

        $age = (int) max(0, Carbon::parse($beat['beat_at'])->diffInSeconds(now()));

        $status = match (true) {
            $age > config('health.heartbeat.max_age_seconds') => 'delayed',
            ($beat['database_ok'] ?? false) !== true => 'failing',
            default => 'ok',
        };

        return ['status' => $status, 'beat_at' => $beat['beat_at'], 'age_seconds' => $age];
    }

    /**
     * Process monitoring: each configured process name => true (running),
     * false (not running) or null (the process list could not be read).
     *
     * @return array<string, ?bool>
     */
    public function processes(): array
    {
        $running = $this->runningProcessNames();

        return collect(config('health.processes'))
            ->mapWithKeys(fn (string $name) => [$name => $running === null ? null : in_array(strtolower($name), $running, true)])
            ->all();
    }

    // Everything health:check reports
    public function report(): array
    {
        return [
            'database' => $this->database(),
            'heartbeat' => $this->heartbeat(),
            'heartbeat_required' => (bool) config('health.heartbeat.required'),
            'processes' => $this->processes(),
        ];
    }

    // Healthy when the database answers, every monitored process runs, and
    // (only when the scheduler is expected to run) the heartbeat is recent
    public function healthy(array $report): bool
    {
        return $report['database']['ok']
            && ! in_array(false, $report['processes'], true)
            && (! $report['heartbeat_required'] || $report['heartbeat']['status'] === 'ok');
    }

    // Lower-case names of the running processes, or null if unknown
    private function runningProcessNames(): ?array
    {
        $windows = PHP_OS_FAMILY === 'Windows';

        try {
            $result = Process::timeout(10)->run($windows ? 'tasklist /FO CSV /NH' : 'ps -A -o comm=');
        } catch (Throwable $e) {
            Log::warning('Health check: the process list could not be read.', ['exception' => $e]);

            return null;
        }

        if (! $result->successful() || trim($result->output()) === '') {
            return null;
        }

        return collect(preg_split('/\R/', trim($result->output())))
            // tasklist CSV: "mysqld.exe","1234",...; ps: /path/to/mysqld
            ->map(fn (string $line) => strtolower($windows ? (str_getcsv($line)[0] ?? '') : basename(trim($line))))
            ->filter()
            ->values()
            ->all();
    }
}
