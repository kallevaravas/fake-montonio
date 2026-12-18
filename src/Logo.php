<?php

declare(strict_types=1);

namespace FakeMontonio;

/**
 * The logos of the banks and methods: a plain PNG badge with the name, as Montonio's logos are PNGs. Real bank and card
 * logos are their owners' trademarks, so the fake draws none of them. GD's built-in font draws the text, so no font
 * file is needed.
 */
final class Logo
{
    private const WIDTH = 120;
    private const HEIGHT = 48;

    /** GD's built-in font 4: 8 by 16 pixels a character */
    private const FONT = 4;

    /** Characters that fit one line of the badge */
    private const LINE = 13;

    /** Letters the built-in font cannot draw, as the nearest plain letter */
    private const PLAIN = ['Š' => 'S', 'š' => 's', 'ų' => 'u', 'ä' => 'a', 'ö' => 'o', 'é' => 'e', 'Ä' => 'A', 'Ö' => 'O'];

    /**
     * The badge of a name as PNG; a long name takes two lines, broken at the space nearest its middle.
     *
     * @param string $name
     * @return string
     */
    public static function png(string $name): string
    {
        $image = imagecreatetruecolor(self::WIDTH, self::HEIGHT);
        $paper = (int)imagecolorallocate($image, 0xec, 0xef, 0xf6);
        $rule = (int)imagecolorallocate($image, 0xc4, 0xca, 0xd8);
        $ink = (int)imagecolorallocate($image, 0x16, 0x1a, 0x26);
        imagefilledrectangle($image, 0, 0, self::WIDTH - 1, self::HEIGHT - 1, $paper);
        imagerectangle($image, 0, 0, self::WIDTH - 1, self::HEIGHT - 1, $rule);

        $lines = self::lines(strtr($name, self::PLAIN));
        $charWidth = imagefontwidth(self::FONT);
        $lineHeight = imagefontheight(self::FONT);
        $top = intdiv(self::HEIGHT - count($lines) * $lineHeight, 2);
        foreach ($lines as $i => $line) {
            $left = max(2, intdiv(self::WIDTH - strlen($line) * $charWidth, 2));
            imagestring($image, self::FONT, $left, $top + $i * $lineHeight, $line, $ink);
        }

        ob_start();
        imagepng($image);

        return (string)ob_get_clean();
    }

    /**
     * The name on one line when it fits, else on two, broken at the space nearest its middle. A long name without a
     * space stays on one line.
     *
     * @param string $name
     * @return list<string>
     */
    private static function lines(string $name): array
    {
        $length = strlen($name);
        if ($length <= self::LINE) {
            return [$name];
        }
        $best = null;
        for ($i = 1; $i < $length - 1; $i++) {
            if ($name[$i] === ' ' && ($best === null || abs($i - $length / 2) < abs($best - $length / 2))) {
                $best = $i;
            }
        }

        return $best === null ? [$name] : [substr($name, 0, $best), substr($name, $best + 1)];
    }
}
