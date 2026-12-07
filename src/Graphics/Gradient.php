<?php

declare(strict_types=1);

namespace Callismart\PhpPdf\Graphics;

use Callismart\PhpPdf\Color;

/**
 * A linear or radial colour gradient with any number of stops.
 */
final class Gradient
{
    /** @var list<array{float,Color}> */
    public readonly array $stops;

    /**
     * @param list<array{float,Color|string}>|list<Color|string> $stops either
     *        [offset 0..1, colour] pairs or bare colours spread evenly
     */
    private function __construct(public readonly string $type, array $stops, public readonly float $angle = 180.0)
    {
        $n = count($stops);
        $norm = [];
        foreach (array_values($stops) as $i => $s) {
            if (is_array($s)) {
                $norm[] = [(float) $s[0], Color::of($s[1])];
            } else {
                $norm[] = [$n > 1 ? $i / ($n - 1) : 0.0, Color::of($s)];
            }
        }
        if (count($norm) === 1) {
            $norm[] = [1.0, $norm[0][1]];
        }
        usort($norm, fn ($a, $b) => $a[0] <=> $b[0]);
        $this->stops = $norm;
    }

    /**
     * Linear gradient. The angle follows CSS: 0deg points up, 90deg to the
     * right, 180deg (default) down.
     *
     * @param list<array{float,Color|string}>|list<Color|string> $stops
     */
    public static function linear(array $stops, float $angle = 180.0): self
    {
        return new self('linear', $stops, $angle);
    }

    /** @param list<array{float,Color|string}>|list<Color|string> $stops */
    public static function radial(array $stops): self
    {
        return new self('radial', $stops);
    }

    /**
     * PDF shading dictionary for the given coordinates (PDF user space).
     *
     * @param list<float> $coords
     * @return array<string,mixed>
     */
    public function shading(array $coords): array
    {
        return [
            'ShadingType' => $this->type === 'linear' ? 2 : 3,
            'ColorSpace' => 'DeviceRGB',
            'Coords' => $coords,
            'Function' => $this->function(),
            'Extend' => [true, true],
        ];
    }

    /** @return array<string,mixed> */
    private function function(): array
    {
        $fns = [];
        $bounds = [];
        $encode = [];
        $stops = $this->stops;
        $first = $stops[0][0];
        $last = $stops[count($stops) - 1][0];
        for ($i = 0; $i < count($stops) - 1; $i++) {
            $fns[] = [
                'FunctionType' => 2, 'Domain' => [0, 1],
                'C0' => array_map('floatval', $stops[$i][1]->toRgb()),
                'C1' => array_map('floatval', $stops[$i + 1][1]->toRgb()),
                'N' => 1,
            ];
            if ($i > 0) {
                $bounds[] = (float) $stops[$i][0];
            }
            $encode[] = 0;
            $encode[] = 1;
        }
        if (count($fns) === 1 && $first == 0.0 && $last == 1.0) {
            return $fns[0];
        }
        // Clamp colours outside [first,last] by adding flat segments.
        if ($first > 0) {
            array_unshift($fns, ['FunctionType' => 2, 'Domain' => [0, 1], 'C0' => array_map('floatval', $stops[0][1]->toRgb()), 'C1' => array_map('floatval', $stops[0][1]->toRgb()), 'N' => 1]);
            array_unshift($bounds, (float) $first);
            array_unshift($encode, 0, 1);
        }
        if ($last < 1) {
            $c = array_map('floatval', $stops[count($stops) - 1][1]->toRgb());
            $fns[] = ['FunctionType' => 2, 'Domain' => [0, 1], 'C0' => $c, 'C1' => $c, 'N' => 1];
            $bounds[] = (float) $last;
            $encode[] = 0;
            $encode[] = 1;
        }
        // Bounds must be strictly increasing for robust viewers.
        $prev = 0.0;
        foreach ($bounds as $k => $b) {
            $b = max($b, $prev + 0.0001);
            $bounds[$k] = min($b, 0.9999);
            $prev = $bounds[$k];
        }
        return ['FunctionType' => 3, 'Domain' => [0, 1], 'Functions' => $fns, 'Bounds' => $bounds, 'Encode' => $encode];
    }
}
