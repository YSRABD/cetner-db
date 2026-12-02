<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * The workbook a change came from (feedback item 10, D-056): an approved import marks every change set it writes
 * with its id. Shared by the file's and the registers' change sets without either module knowing the Imports module.
 */
final class ImportNames
{
    /** @var array<string, ?string> import id => file name, for this request */
    private static array $names = [];

    public static function fileName(?string $importId): ?string
    {
        if ($importId === null) {
            return null;
        }

        if (! array_key_exists($importId, self::$names)) {
            self::$names[$importId] = DB::table('imports')->where('id', $importId)->value('file_name');
        }

        return self::$names[$importId];
    }
}
