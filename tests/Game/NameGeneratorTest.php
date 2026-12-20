<?php

namespace App\Tests\Game;

use App\Game\NameGenerator;
use App\History\Universe;
use App\Market\Rng;
use PHPUnit\Framework\TestCase;

final class NameGeneratorTest extends TestCase
{
    public function testEveryRealStockHasASector(): void
    {
        self::assertSame(array_keys(Universe::SYMBOLS), array_keys(Universe::SECTORS));
    }

    public function testTheNameOfARealStockUsesItsSector(): void
    {
        [$ticker, $company] = NameGenerator::generate(new Rng(1), 'Semiconductor');
        self::assertStringEndsWith(' Semiconductor Inc.', $company);
        self::assertMatchesRegularExpression('/^[A-Z]{4}$/', $ticker);

        [, $fund] = NameGenerator::generate(new Rng(1), 'Index Fund');
        self::assertStringEndsWith(' Index Fund', $fund);
    }
}
