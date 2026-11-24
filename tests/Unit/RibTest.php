<?php

namespace Tests\Unit;

use App\Modules\Tresorerie\Rib;
use PHPUnit\Framework\TestCase;

/**
 * RIB marocain : 24 chiffres, clé modulo 97. L'exemple de référence est le
 * RIB marocain du registre IBAN de SWIFT (MA64 0115 1900 0001 2050 0053 4921).
 */
class RibTest extends TestCase
{
    public function test_le_rib_du_registre_iban_est_valide(): void
    {
        $this->assertTrue(Rib::cleValide('011519000001205000534921'));
        $this->assertSame(21, Rib::cle('0115190000012050005349'));
    }

    public function test_une_cle_fausse_ou_un_chiffre_change_est_refuse(): void
    {
        $this->assertFalse(Rib::cleValide('011519000001205000534922'));
        // Un chiffre du compte change : la clé ne correspond plus.
        $this->assertFalse(Rib::cleValide('011519000001205000534821'));
        $this->assertTrue(Rib::cleValide('007780000123456789012396'));
    }

    public function test_le_format_exige_24_chiffres(): void
    {
        $this->assertFalse(Rib::formatValide('01151900000120500053492'));
        $this->assertFalse(Rib::formatValide('0115190000012050005349211'));
        $this->assertFalse(Rib::formatValide('01151900000120500053492A'));
        $this->assertFalse(Rib::cleValide('01151900000120500053492'));
    }

    public function test_la_saisie_est_normalisee_et_formatee_par_blocs(): void
    {
        $this->assertSame('011519000001205000534921', Rib::normaliser(" 011 519\u{00A0}0000012050005349-21 "));
        $this->assertNull(Rib::normaliser('   '));
        $this->assertSame('011 519 0000012050005349 21', Rib::formater('011519000001205000534921'));
    }

    public function test_une_cle_nulle_s_ecrit_97(): void
    {
        // 22 chiffres × 100 divisible par 97 : la clé vaut 97, jamais « 00 ».
        $vingtDeux = str_pad('97', 22, '0', STR_PAD_LEFT);
        $this->assertSame(97, Rib::cle($vingtDeux));
        $this->assertTrue(Rib::cleValide($vingtDeux.'97'));
        $this->assertFalse(Rib::cleValide($vingtDeux.'00'));
    }
}
