<?php

namespace Tests\Unit\Storage;

use App\Models\StorageLocation;
use App\Support\DatabaseFailure;
use App\Support\SearchTerm;
use Illuminate\Database\QueryException;
use PDOException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

// Module 3 reliability helpers: search parameter validation, database
// failure classification and the edit-form version fingerprint
class ReliabilitySupportTest extends TestCase
{
    private function queryException(string $message): QueryException
    {
        return new QueryException('mysql', 'select 1', [], new PDOException($message));
    }

    // ---------- SearchTerm (tactic 3) ----------

    public function test_search_terms_are_trimmed_text_of_at_most_100_characters(): void
    {
        $this->assertSame('freezer', SearchTerm::from('  freezer  '));
        $this->assertSame(100, mb_strlen(SearchTerm::from(str_repeat('é', 500))));
        $this->assertSame('', SearchTerm::from(null));
        $this->assertSame('', SearchTerm::from(['freezer']));
        $this->assertSame('', SearchTerm::from(42));
    }

    public function test_like_wildcards_and_backslashes_are_escaped(): void
    {
        $this->assertSame('%freezer%', SearchTerm::contains('freezer'));
        $this->assertSame('%100\%%', SearchTerm::contains('100%'));
        $this->assertSame('%a\_b%', SearchTerm::contains('a_b'));
        $this->assertSame('%a\\\\b%', SearchTerm::contains('a\\b'));
    }

    // ---------- DatabaseFailure (tactic 7) ----------

    public function test_connection_failures_are_told_apart_from_other_database_errors(): void
    {
        $refused = $this->queryException('SQLSTATE[HY000] [2002] No connection could be made because the target machine actively refused it');
        $denied = $this->queryException("SQLSTATE[HY000] [1045] Access denied for user 'x'@'localhost'");
        $goneAway = new PDOException('SQLSTATE[HY000]: General error: 2006 MySQL server has gone away');
        $lost = $this->queryException('SQLSTATE[HY000]: General error: 2013 Lost connection to MySQL server during query');
        $diskFull = $this->queryException('SQLSTATE[HY000]: General error: 1030 Got error 28 "No space left on device"');
        $duplicate = $this->queryException("SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry 'Freezer A'");

        $this->assertTrue(DatabaseFailure::cannotConnect($refused));
        $this->assertTrue(DatabaseFailure::cannotConnect($denied));
        $this->assertFalse(DatabaseFailure::cannotConnect($goneAway));

        foreach ([$refused, $denied, $goneAway, $lost] as $e) {
            $this->assertTrue(DatabaseFailure::unavailable($e), $e->getMessage());
        }

        foreach ([$diskFull, $duplicate, new RuntimeException('Something else')] as $e) {
            $this->assertFalse(DatabaseFailure::unavailable($e), $e->getMessage());
        }
    }

    public function test_the_nothing_saved_message_has_no_technical_details(): void
    {
        $this->assertStringNotContainsString('SQL', DatabaseFailure::NOTHING_SAVED);
        $this->assertStringContainsString('Nothing was changed', DatabaseFailure::NOTHING_SAVED);
    }

    // ---------- Edit-form version ----------

    public function test_the_version_changes_whenever_an_editable_field_changes(): void
    {
        $attributes = ['name' => 'Freezer A', 'type' => 'Freezer', 'is_active' => true, 'description' => null, 'quantity' => null,
            'capacity' => '100.00', 'capacity_unit' => 'kg', 'min_temperature' => '-25.0', 'max_temperature' => '-18.0'];
        $version = (new StorageLocation($attributes))->version();

        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $version);
        $this->assertSame($version, (new StorageLocation($attributes))->version());

        foreach (StorageLocation::EDITABLE as $field) {
            $changed = $attributes;
            $changed[$field] = match ($field) {
                'is_active' => false,
                'quantity' => 5,
                'capacity', 'min_temperature', 'max_temperature' => '-1.5',
                default => 'changed',
            };

            $this->assertNotSame($version, (new StorageLocation($changed))->version(), "Changing {$field} must change the version.");
        }
    }
}
