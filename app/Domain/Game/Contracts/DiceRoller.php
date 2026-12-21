<?php

namespace App\Domain\Game\Contracts;

use App\Domain\Game\Enums\DieFace;

interface DiceRoller
{
    /**
     * Roll both 12-sided dice and return the resulting faces.
     *
     * @return array{green: DieFace, red: DieFace}
     */
    public function roll(): array;
}
