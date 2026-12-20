<?php

namespace App\History;

/**
 * The stocks and funds a historical game can draw from.
 */
final class Universe
{
    public const array SYMBOLS = [
        'AAPL' => 'Apple Inc.',
        'MSFT' => 'Microsoft Corporation',
        'AMZN' => 'Amazon.com, Inc.',
        'GOOGL' => 'Alphabet Inc.',
        'META' => 'Meta Platforms, Inc.',
        'NVDA' => 'NVIDIA Corporation',
        'TSLA' => 'Tesla, Inc.',
        'NFLX' => 'Netflix, Inc.',
        'AMD' => 'Advanced Micro Devices, Inc.',
        'INTC' => 'Intel Corporation',
        'CSCO' => 'Cisco Systems, Inc.',
        'ORCL' => 'Oracle Corporation',
        'IBM' => 'International Business Machines Corporation',
        'JPM' => 'JPMorgan Chase & Co.',
        'BAC' => 'Bank of America Corporation',
        'GS' => 'The Goldman Sachs Group, Inc.',
        'V' => 'Visa Inc.',
        'MA' => 'Mastercard Incorporated',
        'XOM' => 'Exxon Mobil Corporation',
        'CVX' => 'Chevron Corporation',
        'KO' => 'The Coca-Cola Company',
        'PEP' => 'PepsiCo, Inc.',
        'WMT' => 'Walmart Inc.',
        'COST' => 'Costco Wholesale Corporation',
        'HD' => 'The Home Depot, Inc.',
        'MCD' => "McDonald's Corporation",
        'SBUX' => 'Starbucks Corporation',
        'NKE' => 'NIKE, Inc.',
        'DIS' => 'The Walt Disney Company',
        'BA' => 'The Boeing Company',
        'CAT' => 'Caterpillar Inc.',
        'GE' => 'General Electric Company',
        'F' => 'Ford Motor Company',
        'PFE' => 'Pfizer Inc.',
        'JNJ' => 'Johnson & Johnson',
        'MRK' => 'Merck & Co., Inc.',
        'UNH' => 'UnitedHealth Group Incorporated',
        'T' => 'AT&T Inc.',
        'VZ' => 'Verizon Communications Inc.',
        'SPY' => 'SPDR S&P 500 ETF Trust',
        'QQQ' => 'Invesco QQQ Trust',
        'IWM' => 'iShares Russell 2000 ETF',
    ];

    /**
     * The sector in the fictional name of each stock. Each sector is shared by several stocks where possible, so the
     * name fits the business without giving the stock away.
     */
    public const array SECTORS = [
        'AAPL' => 'Technologies',
        'MSFT' => 'Technologies',
        'AMZN' => 'Digital',
        'GOOGL' => 'Digital',
        'META' => 'Digital',
        'NVDA' => 'Semiconductor',
        'TSLA' => 'Motors',
        'NFLX' => 'Media',
        'AMD' => 'Semiconductor',
        'INTC' => 'Semiconductor',
        'CSCO' => 'Technologies',
        'ORCL' => 'Technologies',
        'IBM' => 'Technologies',
        'JPM' => 'Financial',
        'BAC' => 'Financial',
        'GS' => 'Financial',
        'V' => 'Payments',
        'MA' => 'Payments',
        'XOM' => 'Energy',
        'CVX' => 'Energy',
        'KO' => 'Beverages',
        'PEP' => 'Beverages',
        'WMT' => 'Retail',
        'COST' => 'Retail',
        'HD' => 'Retail',
        'MCD' => 'Restaurants',
        'SBUX' => 'Restaurants',
        'NKE' => 'Apparel',
        'DIS' => 'Media',
        'BA' => 'Industries',
        'CAT' => 'Industries',
        'GE' => 'Industries',
        'F' => 'Motors',
        'PFE' => 'Healthcare',
        'JNJ' => 'Healthcare',
        'MRK' => 'Healthcare',
        'UNH' => 'Healthcare',
        'T' => 'Communications',
        'VZ' => 'Communications',
        'SPY' => 'Index Fund',
        'QQQ' => 'Index Fund',
        'IWM' => 'Index Fund',
    ];

    /** The benchmark used to scale index volatility to a stock. */
    public const string BENCHMARK = 'SPY';

    private const array FUNDS = ['SPY', 'QQQ', 'IWM'];

    public static function isFund(string $symbol): bool
    {
        return \in_array($symbol, self::FUNDS, true);
    }
}
