<?php

namespace SUBandL\Update;

/**
 * Whether the previous version's code can go on working after these migrations
 * ran, wholly or in part. Then a failed update can still be undone by putting
 * the old files back. Only plain additions count (new tables, new columns that
 * may stay empty, indexes); anything not recognised as one is taken as a risk.
 */
class MigrationRisk
{
    /** @param iterable<string> $files migration files */
    public static function onlyAdds(iterable $files): bool
    {
        foreach ($files as $file) {
            $code = @file_get_contents($file);
            if ($code === false || ! self::upOnlyAdds($code)) {
                return false;
            }
        }

        return true;
    }

    private static function upOnlyAdds(string $code): bool
    {
        // Comments and text can mention "drop" without doing it.
        $plain = '';
        foreach (token_get_all($code) as $token) {
            if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            $plain .= is_array($token) ? $token[1] : $token;
        }

        if (! preg_match('/function\s+up\s*\(/i', $plain, $m, PREG_OFFSET_CAPTURE)) {
            return false;
        }
        $up = substr($plain, $m[0][1] + strlen($m[0][0]));
        // Helper methods of the migration are called from up(): only down() is left out.
        $up = preg_replace('/function\s+down\s*\(.*$/is', '', $up);
        if (preg_match('/function\s+(?!\()\w+\s*\(/i', $plain) && preg_match('/\$this->|self::|static::/', $up)) {
            return false;
        }

        if (preg_match('/drop|rename|->change\s*\(|modify|truncate|delete|->update|updateOr|upsert|increment|decrement|->(save|sync|detach|exec|forceFill|call|run)\w*\s*\(|statement\s*\(|unprepared|Artisan::|->foreign|constrained|cascade|DB::(?!table|raw|getDriverName|connection)/i', $up)) {
            return false;
        }

        // What other code does, and columns whose type is only known when it
        // runs, cannot be told from here.
        if (preg_match('/->\s*[{$]|\b(require|include)(_once)?\b|\bnew\s+(?!class\b)|\b(app|resolve|call_user_func\w*)\s*\(|\b(?!(?:Schema|DB|Str|Carbon)::)\w+::\w+\s*\(/i', $up)) {
            return false;
        }

        // Columns added to a table that exists: old code does not fill them.
        foreach (preg_split('/(?=Schema::)/', $up) as $part) {
            if (! preg_match('/^Schema::(connection\([^)]*\)->)?table\s*\(/', $part)) {
                continue;
            }
            preg_match_all('/\$\w+->(\w+)\s*\([^;]*;/s', $part, $columns, PREG_SET_ORDER);
            foreach ($columns as [$definition, $type]) {
                if (in_array($type, ['index', 'fullText', 'rawIndex', 'timestamps', 'nullableTimestamps', 'softDeletes', 'rememberToken', 'nullableMorphs'], true)) {
                    continue;
                }
                if (preg_match('/->unique\s*\(/', $definition) || ! preg_match('/->(nullable|default|useCurrent)\s*\(/', $definition)) {
                    return false;
                }
            }
        }

        return true;
    }
}
