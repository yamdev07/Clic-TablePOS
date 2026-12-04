<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class FrozenTimestampsTest extends TestCase
{
    use RefreshDatabase;

    public function test_no_column_rewrites_itself_when_its_row_is_updated(): void
    {
        $columns = DB::select(
            "SELECT TABLE_NAME AS t, COLUMN_NAME AS c FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND EXTRA LIKE '%on update%'"
        );

        // En cas d'échec, le message liste les colonnes concernées (table.colonne)
        $this->assertSame([], array_map(fn ($column) => $column->t.'.'.$column->c, $columns));
    }
}
