<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION forbid_ledger_change() RETURNS trigger AS $$
BEGIN
    RAISE EXCEPTION 'The ledger is append-only: % is not allowed on %', TG_OP, TG_TABLE_NAME;
END;
$$ LANGUAGE plpgsql;
SQL);

        DB::unprepared('CREATE TRIGGER ledger_entries_append_only BEFORE UPDATE OR DELETE ON ledger_entries FOR EACH ROW EXECUTE FUNCTION forbid_ledger_change();');
        DB::unprepared('CREATE TRIGGER ledger_signatures_append_only BEFORE UPDATE OR DELETE ON ledger_signatures FOR EACH ROW EXECUTE FUNCTION forbid_ledger_change();');
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS ledger_signatures_append_only ON ledger_signatures;');
        DB::unprepared('DROP TRIGGER IF EXISTS ledger_entries_append_only ON ledger_entries;');
        DB::unprepared('DROP FUNCTION IF EXISTS forbid_ledger_change();');
    }
};