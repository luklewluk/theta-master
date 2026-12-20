<?php

namespace App\Coach;

final readonly class Advice
{
    /**
     * @param list<string>          $reasons
     * @param array<string, string> $metrics
     * @param list<Suggestion>      $suggestions
     * @param list<string>          $contracts keys of the positions the advice is about
     */
    public function __construct(
        public Flag $flag,
        public string $title,
        public array $reasons,
        public array $metrics = [],
        public array $suggestions = [],
        public array $contracts = [],
    ) {
    }
}
