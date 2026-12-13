<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use PDOException;
use Throwable;

/**
 * Creates the first administrator on a fresh (production) database, where
 * nobody can sign in yet. There is no public registration page, and the admin
 * area only creates staff accounts, so this is the one way in.
 *
 * Safety:
 *  - only runs while there is no active administrator;
 *  - two runs at the same time cannot both create one: the check and the
 *    insert run under a lock in MySQL (createAdministrator());
 *  - asks for every value interactively and never accepts the password as an
 *    option or argument (shell history, process list, Railway logs);
 *  - reads the password with hidden input and refuses to fall back to
 *    visible input;
 *  - the password is hashed by the User model ("hashed" cast) and is never
 *    printed or logged;
 *  - database errors are reported with a fixed message: no SQL, connection
 *    details or password hash is printed or logged;
 *  - an existing account with the same email is never changed or promoted.
 */
class CreateFirstAdmin extends Command
{
    protected $signature = 'admin:create-first';

    protected $description = 'Create the first administrator account (only when no active administrator exists)';

    // Results of createAdministrator()
    public const CREATED = 'created';

    public const ADMIN_EXISTS = 'admin_exists';

    public const BUSY = 'busy';

    public const EMAIL_TAKEN = 'email_taken';

    public const DATABASE_ERROR = 'database_error';

    // Lock held in the cache_locks table while one run checks and creates
    public const LOCK_NAME = 'admin:create-first';

    public const LOCK_SECONDS = 60;

    private const DATABASE_ERROR_MESSAGE = 'The database could not complete the request. No account was created. Check that the database is reachable and try again.';

    public function handle(): int
    {
        if (! $this->input->isInteractive()) {
            $this->error('Run this command interactively. The password is never accepted as an option.');

            return self::FAILURE;
        }

        try {
            return $this->askAndCreate();
        } catch (QueryException|PDOException $e) {
            // e.g. the database cannot be reached for the first check or the
            // email validation. Never show the exception: it contains SQL.
            $this->logDatabaseFailure($e);
            $this->error(self::DATABASE_ERROR_MESSAGE);

            return self::FAILURE;
        }
    }

    private function askAndCreate(): int
    {
        if ($this->activeAdministratorExists()) {
            $this->error('An active administrator already exists. Sign in with that account; this command only creates the first administrator.');

            return self::FAILURE;
        }

        $this->info('Create the first Chicago Chicken City administrator.');

        $name = trim((string) $this->ask('Full name'));
        $email = Str::lower(trim((string) $this->ask('Email address')));
        // Hidden input; false = never fall back to showing what is typed
        $password = (string) $this->secret('Password (hidden; at least 12 characters with upper and lower case letters, a number and a symbol)', false);
        $confirmation = (string) $this->secret('Confirm the password', false);

        $validator = Validator::make([
            'name' => $name,
            'email' => $email,
            'password' => $password,
            'password_confirmation' => $confirmation,
        ], [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')],
            'password' => ['required', 'confirmed', Password::min(12)->letters()->mixedCase()->numbers()->symbols()],
        ], [
            'email.unique' => 'An account with this email address already exists. It was not changed.',
        ]);

        if ($validator->fails()) {
            // Validation messages never contain the values that were typed
            foreach ($validator->errors()->all() as $message) {
                $this->error($message);
            }

            $this->line('No account was created.');

            return self::FAILURE;
        }

        if (! $this->confirm("Create administrator \"{$name}\" <{$email}>?", false)) {
            $this->line('Cancelled. No account was created.');

            return self::FAILURE;
        }

        $result = $this->createAdministrator($name, $email, $password);

        if ($result === self::CREATED) {
            $this->info("Administrator account created for {$email}. Sign in at " . rtrim((string) config('app.url'), '/') . '/login');

            return self::SUCCESS;
        }

        $this->error(match ($result) {
            self::BUSY => 'Another admin:create-first run is in progress. No account was created. Wait a minute, then run the command again.',
            self::ADMIN_EXISTS => 'An active administrator was created in the meantime. No account was created.',
            self::EMAIL_TAKEN => 'An account with this email address already exists. It was not changed. No account was created.',
            default => self::DATABASE_ERROR_MESSAGE,
        });

        return self::FAILURE;
    }

    /**
     * Create the administrator if there is still no active one. Safe when
     * several processes call it at the same time: the check and the insert
     * run while holding a lock in MySQL (the cache_locks table, written by
     * the "database" cache store whatever CACHE_STORE says). A row-level
     * SELECT ... FOR UPDATE is not enough on its own: on an empty users table
     * InnoDB only takes gap locks, which do not block each other.
     *
     * Returns one of the result constants. Never throws a database exception
     * and never prints anything.
     */
    public function createAdministrator(string $name, string $email, string $password): string
    {
        try {
            $lock = Cache::store('database')->lock(self::LOCK_NAME, self::LOCK_SECONDS);

            // Do not wait: another run is in the middle of creating one
            if (! $lock->get()) {
                return self::BUSY;
            }
        } catch (QueryException|PDOException $e) {
            $this->logDatabaseFailure($e);

            return self::DATABASE_ERROR;
        }

        try {
            $admin = DB::transaction(function () use ($name, $email, $password) {
                if ($this->activeAdministratorExists(lock: true)) {
                    return null;
                }

                $admin = new User(['name' => $name, 'email' => $email, 'password' => $password]);
                // role and is_active are never mass assigned (see User::$fillable)
                $admin->role = 'admin';
                $admin->is_active = true;
                $admin->save();

                return $admin;
            });

            if ($admin === null) {
                return self::ADMIN_EXISTS;
            }

            // Audit trail without personal details or the password
            Log::info('First administrator account created with admin:create-first.', ['user_id' => $admin->id]);

            return self::CREATED;
        } catch (UniqueConstraintViolationException) {
            return self::EMAIL_TAKEN;
        } catch (QueryException|PDOException $e) {
            $this->logDatabaseFailure($e);

            return self::DATABASE_ERROR;
        } finally {
            // Always give the lock back, also after an error. If even that
            // fails (database gone), the lock expires after LOCK_SECONDS.
            try {
                $lock->release();
            } catch (Throwable $e) {
                Log::warning('admin:create-first could not release its lock; it expires after ' . self::LOCK_SECONDS . ' seconds.', ['exception' => get_class($e)]);
            }
        }
    }

    private function activeAdministratorExists(bool $lock = false): bool
    {
        $query = User::query()->where('role', 'admin')->where('is_active', true);

        return ($lock ? $query->lockForUpdate() : $query)->exists();
    }

    // Only the kind of error is logged: the exception message would contain
    // the SQL and its bindings (name, email, password hash)
    private function logDatabaseFailure(Throwable $e): void
    {
        Log::error('admin:create-first stopped because of a database error. No account was created.', [
            'exception' => get_class($e),
            'sqlstate' => $e instanceof QueryException || $e instanceof PDOException ? ($e->errorInfo[0] ?? null) : null,
            'driver_code' => $e instanceof QueryException || $e instanceof PDOException ? ($e->errorInfo[1] ?? null) : null,
        ]);
    }
}
