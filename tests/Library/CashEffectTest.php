<?php

namespace ControleOnline\Tests\Library;

use ControleOnline\Library\CashEffect;
use PHPUnit\Framework\TestCase;

class CashEffectTest extends TestCase
{
    public function testSqlAndDqlExcludeBothJsonSpellings(): void
    {
        $sql = CashEffect::sql("i");
        self::assertStringContainsString("i.other_informations NOT LIKE \x27%\"cash_effect\":false%\x27", $sql);
        self::assertStringContainsString("i.other_informations NOT LIKE \x27%\"cash_effect\": false%\x27", $sql);
        self::assertStringContainsString("inv.otherInformations NOT LIKE", CashEffect::dql("inv"));
    }

    public function testIsNonCash(): void
    {
        self::assertTrue(CashEffect::isNonCash("{\"MercadoLivre\":{\"cash_effect\":false}}"));
        self::assertTrue(CashEffect::isNonCash(["cash_effect" => false]));
        self::assertFalse(CashEffect::isNonCash("{\"MercadoLivre\":{\"cash_effect\":true}}"));
        self::assertFalse(CashEffect::isNonCash("{}"));
        self::assertFalse(CashEffect::isNonCash(null));
    }
}
