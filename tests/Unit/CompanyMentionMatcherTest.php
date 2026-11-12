<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Core\Services\CompanyMentionMatcher;
use PHPUnit\Framework\TestCase;

final class CompanyMentionMatcherTest extends TestCase
{
    private CompanyMentionMatcher $matcher;

    protected function setUp(): void
    {
        parent::setUp();
        $this->matcher = new CompanyMentionMatcher();
    }

    public function test_matches_company_ignoring_accents_case_and_generic_words(): void
    {
        $companies = [
            1 => 'Estancia El Ombú S.A.',
            2 => 'Establecimiento La Tranquera S.R.L.',
        ];

        $this->assertSame([1], $this->matcher->match('registrá 20 rollos en el ombu', $companies));
        $this->assertSame([2], $this->matcher->match('¿Cuántas cabezas hay en LA TRANQUERA?', $companies));
    }

    public function test_requires_all_significant_words_in_consecutive_order(): void
    {
        $companies = [
            1 => 'San Pedro Agropecuaria',
            2 => 'Don Juan Carlos Ganadera S.A.S.',
        ];

        $this->assertSame([1], $this->matcher->match('revisá el rodeo en san pedro hoy', $companies));
        $this->assertSame([], $this->matcher->match('pedro dijo que san antonio viene mañana', $companies));
        $this->assertSame([], $this->matcher->match('habló pedro de la vacuna', $companies));
        $this->assertSame([2], $this->matcher->match('en don juan carlos tenemos 80 vientres', $companies));
        $this->assertSame([], $this->matcher->match('don juan habló con carlos ayer', $companies));
    }

    public function test_never_matches_a_company_with_only_generic_words(): void
    {
        $companies = [
            1 => 'La Estancia S.A.',
            2 => 'Cabaña El Ceibo',
        ];

        $this->assertSame([], $this->matcher->match('estoy en la estancia viendo el lote', $companies));
        $this->assertSame([2], $this->matcher->match('estoy en la estancia el ceibo', $companies));
    }

    public function test_rejects_partial_word_matches_and_returns_multiple_when_several_named(): void
    {
        $companies = [
            1 => 'Estancia Sol',
            2 => 'Campo Norte',
        ];

        $this->assertSame([], $this->matcher->match('los animales están tomando solcito en la pradera', $companies));
        $this->assertSame([1, 2], $this->matcher->match('compará el stock de sol con el de norte', $companies));
    }
}
