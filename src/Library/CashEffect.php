<?php

namespace ControleOnline\Library;

/**
 * Competence entries (e.g. cost of goods and packaging of marketplace orders, api-platform-integration#407)
 * are stored with `cash_effect = false` inside invoice.other_informations. They never move money, so every
 * cash view (lists of accounts, totals, cash register, monthly report) must ignore them.
 */
final class CashEffect
{
    /** Matches the flag with or without the space MySQL adds when it normalizes JSON. */
    private const COMPACT = '%"cash_effect":false%';
    private const SPACED = '%"cash_effect": false%';

    /** SQL predicate (native queries) that keeps only invoices that move cash. */
    public static function sql(string $alias = 'i'): string
    {
        return sprintf(
            "(%1\$s.other_informations IS NULL OR (%1\$s.other_informations NOT LIKE '%2\$s' AND %1\$s.other_informations NOT LIKE '%3\$s'))",
            $alias,
            self::COMPACT,
            self::SPACED
        );
    }

    /** DQL predicate for an Invoice root alias. */
    public static function dql(string $alias): string
    {
        return sprintf(
            "(%1\$s.otherInformations IS NULL OR (%1\$s.otherInformations NOT LIKE '%2\$s' AND %1\$s.otherInformations NOT LIKE '%3\$s'))",
            $alias,
            self::COMPACT,
            self::SPACED
        );
    }

    /** True when other_informations (JSON string/array/object) flags cash_effect = false, at root or in a meta block. */
    public static function isNonCash(mixed $otherInformations): bool
    {
        if (is_string($otherInformations)) {
            $otherInformations = json_decode($otherInformations, true);
        } elseif (is_object($otherInformations)) {
            $otherInformations = json_decode((string) json_encode($otherInformations), true);
        }
        if (!is_array($otherInformations)) {
            return false;
        }
        if (($otherInformations['cash_effect'] ?? true) === false) {
            return true;
        }
        foreach ($otherInformations as $value) {
            if (is_array($value) && ($value['cash_effect'] ?? true) === false) {
                return true;
            }
        }

        return false;
    }
}
