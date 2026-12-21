<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('aircraft_availability_blocks', function (Blueprint $table) {
            $table->foreignId('empty_leg_id')->nullable()->unique()
                ->constrained('empty_legs')->restrictOnDelete();
        });

        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION guard_empty_leg_aircraft_window() RETURNS trigger
            LANGUAGE plpgsql AS $$
            DECLARE
                zone text := TG_ARGV[0];
                local_now timestamp;
                target bigint;
                protected_leg bigint;
                exclude_id bigint;
                own_deadline timestamptz;
                own_confirmed boolean;
                is_conflict boolean;
            BEGIN
                -- Existing rows retain their identity. Changes to a shared window
                -- are allowed only while they preserve all current commitments.
                IF TG_TABLE_NAME = 'aircraft_availability_blocks' AND TG_OP <> 'INSERT' THEN
                    exclude_id := OLD.id;
                    IF OLD.empty_leg_id IS NOT NULL AND (
                        OLD.status IN ('active','booked') OR
                        (OLD.status = 'held' AND OLD.hold_expires_at > (clock_timestamp() AT TIME ZONE zone))
                    ) THEN
                        PERFORM id FROM aircraft WHERE id = OLD.aircraft_id FOR UPDATE;
                        SELECT max(b.expires_at) FILTER (WHERE b.status = 'held' AND b.expires_at > clock_timestamp()),
                               coalesce(bool_or(b.status = 'confirmed'), false)
                        INTO own_deadline, own_confirmed
                        FROM empty_leg_bookings b JOIN empty_leg_publications p ON p.id = b.publication_id
                        WHERE p.empty_leg_id = OLD.empty_leg_id;

                        IF own_deadline IS NOT NULL OR own_confirmed THEN
                            IF TG_OP = 'DELETE' THEN
                                RAISE EXCEPTION 'EMPTY_LEG_AIRCRAFT_CONFLICT' USING ERRCODE = '23P01';
                            END IF;
                            IF NEW.empty_leg_id IS DISTINCT FROM OLD.empty_leg_id
                                OR NEW.aircraft_id IS DISTINCT FROM OLD.aircraft_id
                                OR NEW.start_datetime IS DISTINCT FROM OLD.start_datetime
                                OR NEW.end_datetime IS DISTINCT FROM OLD.end_datetime
                                OR NOT ((own_confirmed AND NEW.status = 'booked') OR (
                                    NOT own_confirmed AND NEW.status = 'held'
                                    AND NEW.hold_expires_at IS NOT NULL
                                    AND NEW.hold_expires_at >= (own_deadline AT TIME ZONE zone)
                                )) THEN
                                RAISE EXCEPTION 'EMPTY_LEG_AIRCRAFT_CONFLICT' USING ERRCODE = '23P01';
                            END IF;
                        END IF;
                    END IF;
                END IF;

                IF TG_OP = 'DELETE' THEN RETURN OLD; END IF;
                target := NEW.aircraft_id;

                IF TG_TABLE_NAME = 'aircraft_availability_blocks' THEN
                    protected_leg := NEW.empty_leg_id;
                    IF NEW.status NOT IN ('active','booked','held')
                        OR (NEW.status = 'held' AND NEW.hold_expires_at IS NULL) THEN
                        RETURN NEW;
                    END IF;
                ELSIF lower(NEW.status) NOT IN ('occupied','blocked','maintenance','inspection','repositioning','booked','held') THEN
                    RETURN NEW;
                END IF;

                PERFORM id FROM aircraft WHERE id = target FOR UPDATE;
                local_now := clock_timestamp() AT TIME ZONE zone;

                IF TG_TABLE_NAME = 'aircraft_availability_blocks' THEN
                    IF NEW.status = 'held' AND NEW.hold_expires_at <= local_now THEN RETURN NEW; END IF;
                END IF;

                -- Restrict only conflicts involving Empty Legs. Legacy charter
                -- windows may already overlap each other for compatible reasons.
                SELECT EXISTS (
                    SELECT 1 FROM aircraft_availability_blocks b
                    WHERE b.aircraft_id = target AND b.id IS DISTINCT FROM exclude_id
                      AND (protected_leg IS NOT NULL OR b.empty_leg_id IS NOT NULL)
                      AND (b.status IN ('active','booked') OR (b.status = 'held' AND b.hold_expires_at > local_now))
                      AND b.start_datetime < NEW.end_datetime AND b.end_datetime > NEW.start_datetime
                ) INTO is_conflict;

                IF NOT is_conflict AND protected_leg IS NOT NULL THEN
                    SELECT EXISTS (
                        SELECT 1 FROM aircraft_availability a
                        WHERE a.aircraft_id = target
                          AND lower(a.status) IN ('occupied','blocked','maintenance','inspection','repositioning','booked','held')
                          AND a.start_datetime < NEW.end_datetime AND a.end_datetime > NEW.start_datetime
                    ) INTO is_conflict;
                END IF;

                IF is_conflict THEN
                    RAISE EXCEPTION 'EMPTY_LEG_AIRCRAFT_CONFLICT' USING ERRCODE = '23P01';
                END IF;
                RETURN NEW;
            END;
            $$;
            SQL);

        $zone = DB::getPdo()->quote(config('app.timezone'));

        DB::unprepared("
            CREATE TRIGGER empty_leg_guard_blocks
            BEFORE INSERT OR UPDATE OR DELETE ON aircraft_availability_blocks
            FOR EACH ROW EXECUTE FUNCTION guard_empty_leg_aircraft_window($zone);
            CREATE TRIGGER empty_leg_guard_legacy_availability
            BEFORE INSERT OR UPDATE ON aircraft_availability
            FOR EACH ROW EXECUTE FUNCTION guard_empty_leg_aircraft_window($zone);
        ");
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared('
                DROP TRIGGER IF EXISTS empty_leg_guard_blocks ON aircraft_availability_blocks;
                DROP TRIGGER IF EXISTS empty_leg_guard_legacy_availability ON aircraft_availability;
                DROP FUNCTION IF EXISTS guard_empty_leg_aircraft_window();
            ');
        }

        Schema::table('aircraft_availability_blocks', function (Blueprint $table) {
            $table->dropUnique(['empty_leg_id']);
            $table->dropConstrainedForeignId('empty_leg_id');
        });
    }
};
