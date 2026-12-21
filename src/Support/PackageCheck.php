<?php

namespace SUBandL\Support;

use ZipArchive;

/** Looks for cut-off PHP files in a release zip: when it is built and again before it is installed. */
class PackageCheck
{
    /**
     * The first of these zip entries that is not valid PHP, with the reason, or
     * null. Only files the app cannot start without are read: other vendor
     * packages rightly ship files for PHP versions newer than this one.
     *
     * @param iterable<int> $indexes
     */
    public static function brokenPhpFile(ZipArchive $zip, iterable $indexes): ?string
    {
        if (! Platform::functionEnabled('token_get_all')) {
            return null;
        }

        foreach ($indexes as $i) {
            $name = ltrim(str_replace('\\', '/', (string) $zip->getNameIndex($i)), '/');
            if (! preg_match('#^(app|bootstrap|config|routes|database|public|vendor/composer|vendor/subandl/subandl)/.+\.php$|^vendor/autoload\.php$#', $name)) {
                continue;
            }

            $code = $zip->getFromIndex($i);
            if ($code === false) {
                return "{$name} (could not be read)";
            }

            try {
                @token_get_all($code, TOKEN_PARSE);
            } catch (\ParseError $e) {
                return "{$name} ({$e->getMessage()} on line {$e->getLine()})";
            }
        }

        return null;
    }
}
