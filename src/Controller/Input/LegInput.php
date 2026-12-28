<?php

namespace App\Controller\Input;

use App\Trading\Contract;
use App\Trading\OrderLeg;
use Symfony\Component\Validator\Constraints as Assert;

final class LegInput
{
    /** STK, or C|YYYY-MM-DD|strike, or P|YYYY-MM-DD|strike. */
    #[Assert\Regex('/^(STK|[CP]\|\d{4}-(0[1-9]|1[0-2])-(0[1-9]|[12]\d|3[01])\|\d+(\.\d+)?)$/')]
    public string $contract = '';

    #[Assert\NotEqualTo(0)]
    #[Assert\Range(min: -100_000, max: 100_000)]
    public int $quantity = 0;

    public function toLeg(): OrderLeg
    {
        return new OrderLeg(Contract::fromKey($this->contract), $this->quantity);
    }

    /**
     * @param list<self> $inputs
     *
     * @return list<OrderLeg>
     */
    public static function toLegs(array $inputs): array
    {
        return array_map(static fn (self $input): OrderLeg => $input->toLeg(), $inputs);
    }
}
