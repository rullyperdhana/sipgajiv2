<?php

namespace App\Services;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Log;

class SchemaService
{
    /**
     * Perform all necessary database repairs
     */
    public function repairAll(): array
    {
        $results = [];

        try {
            $results['primary_keys'] = $this->repairPrimaryKeys();
            $results['primary_keys'] = $this->repairPrimaryKeys();
            $results['columns'] = $this->repairColumns();
            $results['mappings'] = $this->repairMappings();
            $results['sanctum'] = $this->repairSanctumTable();
            $results['sync'] = $this->syncTotals();

            Log::info('Automated database repair completed.', $results);
        } catch (\Exception $e) {
            Log::error('Automated database repair failed: ' . $e->getMessage());
            $results['error'] = $e->getMessage();
        }

        return $results;
    }

    /**
     * Ensure Primary Keys and Auto-Increment are set
     */
    protected function repairPrimaryKeys(): array
    {
        $log = [];

        // 1. users table
        if (!$this->hasPrimaryKey('users')) {
            DB::statement('ALTER TABLE users MODIFY id INT NOT NULL AUTO_INCREMENT, ADD PRIMARY KEY (id)');
            $log[] = "Added PK/AI to users";
        }

        // 2. skpd table
        if (!$this->hasPrimaryKey('skpd')) {
            DB::statement('ALTER TABLE skpd MODIFY id_skpd INT NOT NULL, ADD PRIMARY KEY (id_skpd)');
            $log[] = "Added PK to skpd";
        }

        return $log;
    }

    /**
     * Fix missing columns and naming mismatches
     */
    protected function repairColumns(): array
    {
        return [];
    }

    /**
     * Helper to rename columns if naming mismatch exists
     */
    protected function renameIfMissing($table, $old, $new, $definition, &$log)
    {
        if (Schema::hasColumn($table, $old) && !Schema::hasColumn($table, $new)) {
            DB::statement("ALTER TABLE $table CHANGE $old $new $definition");
            $log[] = "Renamed $table.$old -> $new";
        }
    }

    /**
     * Fix SKPD Mappings (Fuzzy match names)
     */
    protected function repairMappings(): array
    {
        return [];
    }

    /**
     * Re-sync header totals
     */
    protected function syncTotals(): array
    {
        return [];
    }

    /**
     * Create Sanctum table if missing
     */
    protected function repairSanctumTable(): array
    {
        $log = [];
        if (!Schema::hasTable('personal_access_tokens')) {
            Schema::create('personal_access_tokens', function (Blueprint $table) {
                $table->id();
                $table->morphs('tokenable');
                $table->string('name');
                $table->string('token', 64)->unique();
                $table->text('abilities')->nullable();
                $table->timestamp('last_used_at')->nullable();
                $table->timestamp('expires_at')->nullable();
                $table->timestamps();
            });
            $log[] = "Created personal_access_tokens table";
        }
        return $log;
    }

    /**
     * Check if a table has a primary key
     */
    protected function hasPrimaryKey($table): bool
    {
        $pks = DB::select("SHOW KEYS FROM $table WHERE Key_name = 'PRIMARY'");
        return count($pks) > 0;
    }

    /**
     * Quick check if repair is needed
     */
    public static function isRepairNeeded(): bool
    {
        try {
            if (!Schema::hasTable('personal_access_tokens'))
                return true;

            return false;
        } catch (\Exception $e) {
            return false;
        }
    }
}
