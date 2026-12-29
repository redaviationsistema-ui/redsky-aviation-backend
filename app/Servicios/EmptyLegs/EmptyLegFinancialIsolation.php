<?php

namespace App\Servicios\EmptyLegs;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/** Verifies the existing single-database, persisted-scope safeguards for Empty Legs. */
final class EmptyLegFinancialIsolation
{
    public function status(): array
    {
        $reasons = [];
        $checks = [];
        $checks['postgresql'] = DB::getDriverName() === 'pgsql';
        if (! $checks['postgresql']) $reasons[] = 'test_financial_scope_requires_postgresql';

        $requiredColumns = [
            'aircraft' => ['is_empty_leg_test'],
            'empty_legs' => ['is_test'],
            'empty_leg_publications' => ['is_test'],
            'empty_leg_bookings' => ['is_test'],
            'empty_leg_payment_attempts' => ['financial_scope', 'stripe_mode'],
        ];
        $checks['scope_schema'] = true;
        foreach ($requiredColumns as $table => $columns) {
            if (! Schema::hasTable($table) || ! Schema::hasColumns($table, $columns)) {
                $checks['scope_schema'] = false;
                $reasons[] = 'test_financial_scope_schema_incomplete';
                break;
            }
        }
        $checks['test_account_and_provider_controls'] = Schema::hasTable('empty_leg_test_accounts')
            && Schema::hasTable('empty_leg_test_providers');
        if (! $checks['test_account_and_provider_controls']) $reasons[] = 'test_account_or_provider_controls_unavailable';

        $checks['database_constraints'] = false;
        if ($checks['postgresql']) {
            try {
                $required = [
                    'empty_legs_aircraft_scope_fk' => 'empty_legs',
                    'empty_leg_publication_scope_fk' => 'empty_leg_publications',
                    'empty_leg_booking_scope_fk' => 'empty_leg_bookings',
                    'empty_leg_payment_scope_valid' => 'empty_leg_payment_attempts',
                ];
                $present = DB::table('pg_constraint as constraints')
                    ->join('pg_class as relations', 'relations.oid', '=', 'constraints.conrelid')
                    ->where('constraints.convalidated', true)->pluck('relations.relname', 'constraints.conname')->all();
                $checks['database_constraints'] = collect($required)->every(
                    fn (string $table, string $constraint): bool => ($present[$constraint] ?? null) === $table,
                );
            } catch (Throwable) {
                $checks['database_constraints'] = false;
            }
            if (! $checks['database_constraints']) $reasons[] = 'test_financial_scope_constraints_unverified';
        }

        return ['verified' => $reasons === [], 'reasons' => array_values(array_unique($reasons)), 'checks' => $checks,
            'model' => 'single_backend_persisted_booking_scope'];
    }
}
