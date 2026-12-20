<?php

namespace App\Trading;

/**
 * Templates for the order ticket. Each leg is [ratio, type, strike offset in widths, expiry slot].
 * Type is C, P or S (stock, ratio in shares). Slot F is the front expiry, B the back expiry.
 */
enum Strategy: string
{
    case LongCall = 'long_call';
    case ShortCall = 'short_call';
    case LongPut = 'long_put';
    case ShortPut = 'short_put';
    case LongStock = 'long_stock';
    case ShortStock = 'short_stock';
    case CoveredCall = 'covered_call';
    case ProtectivePut = 'protective_put';
    case Collar = 'collar';
    case CashSecuredPut = 'cash_secured_put';
    case BullCallSpread = 'bull_call_spread';
    case BearPutSpread = 'bear_put_spread';
    case BullPutSpread = 'bull_put_spread';
    case BearCallSpread = 'bear_call_spread';
    case LongStraddle = 'long_straddle';
    case ShortStraddle = 'short_straddle';
    case LongStrangle = 'long_strangle';
    case ShortStrangle = 'short_strangle';
    case IronCondor = 'iron_condor';
    case IronButterfly = 'iron_butterfly';
    case CallButterfly = 'call_butterfly';
    case PutButterfly = 'put_butterfly';
    case BrokenWingButterfly = 'broken_wing_butterfly';
    case CallCondor = 'call_condor';
    case CallRatioSpread = 'call_ratio_spread';
    case PutRatioSpread = 'put_ratio_spread';
    case CallBackspread = 'call_backspread';
    case PutBackspread = 'put_backspread';
    case CallCalendar = 'call_calendar';
    case PutCalendar = 'put_calendar';
    case CallDiagonal = 'call_diagonal';
    case PutDiagonal = 'put_diagonal';
    case DoubleDiagonal = 'double_diagonal';
    case RiskReversal = 'risk_reversal';
    case JadeLizard = 'jade_lizard';
    case SyntheticLong = 'synthetic_long';
    case SyntheticShort = 'synthetic_short';
    case BoxSpread = 'box_spread';

    public function label(): string
    {
        return match ($this) {
            self::BrokenWingButterfly => 'Broken-wing butterfly (puts)',
            self::CashSecuredPut => 'Cash-secured put',
            self::DoubleDiagonal => 'Double diagonal',
            default => ucfirst(str_replace('_', ' ', $this->value)),
        };
    }

    public function group(): string
    {
        return match ($this) {
            self::LongCall, self::ShortCall, self::LongPut, self::ShortPut, self::LongStock, self::ShortStock => 'Single',
            self::CoveredCall, self::ProtectivePut, self::Collar, self::CashSecuredPut => 'With stock',
            self::BullCallSpread, self::BearPutSpread, self::BullPutSpread, self::BearCallSpread => 'Verticals',
            self::LongStraddle, self::ShortStraddle, self::LongStrangle, self::ShortStrangle => 'Volatility',
            self::IronCondor, self::IronButterfly, self::CallButterfly, self::PutButterfly, self::BrokenWingButterfly, self::CallCondor => 'Wings',
            self::CallRatioSpread, self::PutRatioSpread, self::CallBackspread, self::PutBackspread => 'Ratios',
            self::CallCalendar, self::PutCalendar, self::CallDiagonal, self::PutDiagonal, self::DoubleDiagonal => 'Time spreads',
            self::RiskReversal, self::JadeLizard, self::SyntheticLong, self::SyntheticShort, self::BoxSpread => 'Other',
        };
    }

    public function usesBackExpiry(): bool
    {
        return \in_array('B', array_column($this->legs(), 3), true);
    }

    /**
     * @return list<array{int, string, int, string}>
     */
    public function legs(): array
    {
        return match ($this) {
            self::LongCall => [[1, 'C', 0, 'F']],
            self::ShortCall => [[-1, 'C', 0, 'F']],
            self::LongPut => [[1, 'P', 0, 'F']],
            self::ShortPut => [[-1, 'P', 0, 'F']],
            self::LongStock => [[100, 'S', 0, 'F']],
            self::ShortStock => [[-100, 'S', 0, 'F']],
            self::CoveredCall => [[100, 'S', 0, 'F'], [-1, 'C', 1, 'F']],
            self::ProtectivePut => [[100, 'S', 0, 'F'], [1, 'P', -1, 'F']],
            self::Collar => [[100, 'S', 0, 'F'], [-1, 'C', 1, 'F'], [1, 'P', -1, 'F']],
            self::CashSecuredPut => [[-1, 'P', -1, 'F']],
            self::BullCallSpread => [[1, 'C', 0, 'F'], [-1, 'C', 1, 'F']],
            self::BearPutSpread => [[1, 'P', 0, 'F'], [-1, 'P', -1, 'F']],
            self::BullPutSpread => [[-1, 'P', 0, 'F'], [1, 'P', -1, 'F']],
            self::BearCallSpread => [[-1, 'C', 0, 'F'], [1, 'C', 1, 'F']],
            self::LongStraddle => [[1, 'C', 0, 'F'], [1, 'P', 0, 'F']],
            self::ShortStraddle => [[-1, 'C', 0, 'F'], [-1, 'P', 0, 'F']],
            self::LongStrangle => [[1, 'C', 1, 'F'], [1, 'P', -1, 'F']],
            self::ShortStrangle => [[-1, 'C', 1, 'F'], [-1, 'P', -1, 'F']],
            self::IronCondor => [[1, 'P', -2, 'F'], [-1, 'P', -1, 'F'], [-1, 'C', 1, 'F'], [1, 'C', 2, 'F']],
            self::IronButterfly => [[1, 'P', -1, 'F'], [-1, 'P', 0, 'F'], [-1, 'C', 0, 'F'], [1, 'C', 1, 'F']],
            self::CallButterfly => [[1, 'C', -1, 'F'], [-2, 'C', 0, 'F'], [1, 'C', 1, 'F']],
            self::PutButterfly => [[1, 'P', -1, 'F'], [-2, 'P', 0, 'F'], [1, 'P', 1, 'F']],
            self::BrokenWingButterfly => [[1, 'P', 1, 'F'], [-2, 'P', 0, 'F'], [1, 'P', -2, 'F']],
            self::CallCondor => [[1, 'C', -2, 'F'], [-1, 'C', -1, 'F'], [-1, 'C', 1, 'F'], [1, 'C', 2, 'F']],
            self::CallRatioSpread => [[1, 'C', 0, 'F'], [-2, 'C', 1, 'F']],
            self::PutRatioSpread => [[1, 'P', 0, 'F'], [-2, 'P', -1, 'F']],
            self::CallBackspread => [[-1, 'C', 0, 'F'], [2, 'C', 1, 'F']],
            self::PutBackspread => [[-1, 'P', 0, 'F'], [2, 'P', -1, 'F']],
            self::CallCalendar => [[-1, 'C', 0, 'F'], [1, 'C', 0, 'B']],
            self::PutCalendar => [[-1, 'P', 0, 'F'], [1, 'P', 0, 'B']],
            self::CallDiagonal => [[-1, 'C', 1, 'F'], [1, 'C', -1, 'B']],
            self::PutDiagonal => [[-1, 'P', -1, 'F'], [1, 'P', 1, 'B']],
            self::DoubleDiagonal => [[-1, 'P', -1, 'F'], [-1, 'C', 1, 'F'], [1, 'P', -2, 'B'], [1, 'C', 2, 'B']],
            self::RiskReversal => [[-1, 'P', -1, 'F'], [1, 'C', 1, 'F']],
            self::JadeLizard => [[-1, 'P', -1, 'F'], [-1, 'C', 1, 'F'], [1, 'C', 2, 'F']],
            self::SyntheticLong => [[1, 'C', 0, 'F'], [-1, 'P', 0, 'F']],
            self::SyntheticShort => [[-1, 'C', 0, 'F'], [1, 'P', 0, 'F']],
            self::BoxSpread => [[1, 'C', 0, 'F'], [-1, 'C', 1, 'F'], [1, 'P', 1, 'F'], [-1, 'P', 0, 'F']],
        };
    }
}
