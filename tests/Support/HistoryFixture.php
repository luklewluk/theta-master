<?php

namespace App\Tests\Support;

use App\History\HistoricalDataClient;
use App\History\ScenarioPicker;
use App\History\ScenarioRepository;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;

final class HistoryFixture
{
    public static function repository(?HistoryResponses $responses = null): ScenarioRepository
    {
        return new ScenarioRepository(self::client($responses), new ArrayAdapter());
    }

    public static function client(?HistoryResponses $responses = null): HistoricalDataClient
    {
        return new HistoricalDataClient(new MockHttpClient($responses ?? new HistoryResponses()), new ArrayAdapter());
    }

    public static function picker(ScenarioRepository $repository): ScenarioPicker
    {
        return new ScenarioPicker($repository);
    }
}
