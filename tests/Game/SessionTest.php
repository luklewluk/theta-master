<?php

namespace App\Tests\Game;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class SessionTest extends KernelTestCase
{
    private const int THIRTY_DAYS = 2592000;

    public function testAGameLastsThirtyDaysAndSurvivesADeploy(): void
    {
        $container = self::getContainer();
        $options = $container->getParameter('session.storage.options');

        self::assertSame(self::THIRTY_DAYS, (int) $options['cookie_lifetime']);
        self::assertSame(self::THIRTY_DAYS, (int) $options['gc_maxlifetime']);
        self::assertSame(1, (int) $options['gc_probability'], 'the server cron never cleans the share dir');
        self::assertSame($container->getParameter('kernel.share_dir').'/sessions', $container->getParameter('session.save_path'));
    }
}
