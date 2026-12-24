<?php

/*
 * This file is part of the Fraym package.
 *
 * (c) Alex Garshin <alxgarshin@gmail.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Fraym\Tests\Unit\Vendor;

use PHPUnit\Framework\TestCase;
use WideImage\{TrueColorImage, WideImage};

final class WideImageTest extends TestCase
{
    private const array RED = ['red' => 255, 'green' => 0, 'blue' => 0, 'alpha' => 0];
    private const array BLUE = ['red' => 0, 'green' => 0, 'blue' => 255, 'alpha' => 0];

    /** @dataProvider rightAngles */
    public function testRotatesClockwise(int $angle, int $width, int $height, int $redX, int $redY): void
    {
        $rotated = $this->blueImageWithRedTopLeftPixel()->rotate($angle);

        self::assertSame([$width, $height], [$rotated->getWidth(), $rotated->getHeight()]);
        self::assertSame(self::RED, $rotated->getRGBAt($redX, $redY));
        self::assertSame(self::BLUE, $rotated->getRGBAt($width - 1 - $redX, $height - 1 - $redY));
    }

    public function rightAngles(): array
    {
        return [
            'quarter turn' => [90, 20, 40, 19, 0],
            'half turn' => [180, 40, 20, 39, 19],
            'quarter turn back' => [-90, 20, 40, 0, 39],
            'full turn' => [360, 40, 20, 0, 0],
        ];
    }

    public function testCornersUncoveredByRotationAreTransparentOrOfTheGivenColor(): void
    {
        $image = $this->blueImageWithRedTopLeftPixel();

        self::assertSame(127, $image->rotate(45)->getRGBAt(0, 0)['alpha']);
        self::assertSame(self::RED, $image->rotate(45, $image->allocateColor(255, 0, 0))->getRGBAt(0, 0));
    }

    public function testRoundCornersRotatesItsCornerImage(): void
    {
        $image = $this->blueImageWithRedTopLeftPixel();
        $rounded = $image->roundCorners(8, $image->allocateColor(255, 0, 0));

        foreach ([[0, 0], [39, 0], [39, 19], [0, 19]] as [$x, $y]) {
            self::assertSame(self::RED, $rounded->getRGBAt($x, $y));
        }

        self::assertSame(self::BLUE, $rounded->getRGBAt(20, 10));
    }

    public function testRoundCornersWithoutColorMakesThemTransparent(): void
    {
        $rounded = $this->blueImageWithRedTopLeftPixel()->roundCorners(8);

        foreach ([[0, 0], [39, 0], [39, 19], [0, 19]] as [$x, $y]) {
            self::assertSame(127, $rounded->getRGBAt($x, $y)['alpha']);
        }

        self::assertSame(self::BLUE, $rounded->getRGBAt(20, 10));
    }

    private function blueImageWithRedTopLeftPixel(): TrueColorImage
    {
        $image = WideImage::createTrueColorImage(40, 20);
        $image->fill(0, 0, $image->allocateColor(0, 0, 255));
        $image->setColorAt(0, 0, $image->allocateColor(255, 0, 0));

        return $image;
    }
}
