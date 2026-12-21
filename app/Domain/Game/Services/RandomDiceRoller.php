<?php

namespace App\Domain\Game\Services;

use App\Domain\Game\Contracts\DiceRoller;
use App\Domain\Game\Enums\DieFace;

class RandomDiceRoller implements DiceRoller
{
    /**
     * Roll both 12-sided dice using a cryptographically secure RNG.
     *
     * @return array{green: DieFace, red: DieFace}
     */
    public function roll(): array
    {
        $greenFaces = DieFace::greenDieFaces();
        $redFaces = DieFace::redDieFaces();

        return [
            'green' => $greenFaces[random_int(0, count($greenFaces) - 1)],
            'red' => $redFaces[random_int(0, count($redFaces) - 1)],
        ];
    }
}
