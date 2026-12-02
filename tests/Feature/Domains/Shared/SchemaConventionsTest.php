<?php

use Illuminate\Support\Facades\DB;

function schemaColumns(string $where): array
{
    return array_map(
        fn (object $row): string => $row->table_name.'.'.$row->column_name,
        DB::select("select table_name, column_name from information_schema.columns where table_schema = database() and {$where} order by table_name, column_name"),
    );
}

it('stores every ULID as ascii_bin, so keys are small and foreign keys match', function () {
    expect(schemaColumns("column_type = 'char(26)' and collation_name <> 'ascii_bin'"))->toBe([]);
});

it('stores every time as DATETIME, which has no 2038 limit', function () {
    expect(schemaColumns("data_type = 'timestamp'"))->toBe([]);
});

it('stores every amount of money as a bigint', function () {
    expect(schemaColumns("column_name like '%\\_piastres' and data_type <> 'bigint'"))->toBe([]);
});

it('keeps ascii for ULIDs only, so text columns take Arabic', function () {
    expect(schemaColumns("character_set_name = 'ascii' and column_type <> 'char(26)'"))->toBe([]);
});
