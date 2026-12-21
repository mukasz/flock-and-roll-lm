<?php

namespace Tests\Unit\Domain\Game;

use App\Domain\Game\Enums\Animal;
use App\Domain\Game\Enums\DieFace;
use App\Domain\Game\Services\RandomDiceRoller;
use PHPUnit\Framework\TestCase;

class DieFaceTest extends TestCase
{
    public function test_green_die_has_exact_twelve_face_distribution(): void
    {
        $faces = DieFace::greenDieFaces();
        $counts = $this->countFaces($faces);

        $this->assertCount(12, $faces);
        $this->assertSame([
            'rabbit' => 6,
            'sheep' => 3,
            'pig' => 1,
            'cow' => 1,
            'wolf' => 1,
        ], $counts);
    }

    public function test_red_die_has_exact_twelve_face_distribution(): void
    {
        $faces = DieFace::redDieFaces();
        $counts = $this->countFaces($faces);

        $this->assertCount(12, $faces);
        $this->assertSame([
            'rabbit' => 6,
            'sheep' => 2,
            'pig' => 2,
            'horse' => 1,
            'fox' => 1,
        ], $counts);
    }

    public function test_die_faces_have_polish_labels_and_animal_mapping(): void
    {
        $this->assertSame(Animal::Rabbit, DieFace::Rabbit->toAnimal());
        $this->assertSame(Animal::Sheep, DieFace::Sheep->toAnimal());
        $this->assertSame(Animal::Pig, DieFace::Pig->toAnimal());
        $this->assertSame(Animal::Cow, DieFace::Cow->toAnimal());
        $this->assertSame(Animal::Horse, DieFace::Horse->toAnimal());
        $this->assertNull(DieFace::Fox->toAnimal());
        $this->assertNull(DieFace::Wolf->toAnimal());

        $this->assertSame('Królik', DieFace::Rabbit->label());
        $this->assertSame('Owca', DieFace::Sheep->label());
        $this->assertSame('Świnia', DieFace::Pig->label());
        $this->assertSame('Krowa', DieFace::Cow->label());
        $this->assertSame('Koń', DieFace::Horse->label());
        $this->assertSame('Lis', DieFace::Fox->label());
        $this->assertSame('Wilk', DieFace::Wolf->label());
    }

    public function test_random_dice_roller_returns_valid_die_faces(): void
    {
        $roller = new RandomDiceRoller;

        $result = $roller->roll();

        $this->assertContains($result['green'], DieFace::greenDieFaces());
        $this->assertContains($result['red'], DieFace::redDieFaces());
    }

    /**
     * @param  list<DieFace>  $faces
     * @return array<string, int>
     */
    private function countFaces(array $faces): array
    {
        $counts = [];

        foreach ($faces as $face) {
            $counts[$face->value] = ($counts[$face->value] ?? 0) + 1;
        }

        return $counts;
    }
}
