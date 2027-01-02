<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

namespace local_meetinghouse_transcript\output;

/**
 * A PDF that prints names in any script.
 *
 * Helvetica is built into every PDF reader and has the letters of western Europe only: it prints an Arabic name, and
 * half of a Turkish or a Polish one, as question marks. Text that it cannot print is set in one of the fonts that come
 * with Moodle, and everything else stays as it was.
 *
 * For a class that extends Moodle's pdf class and sets its text in helvetica.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
trait pdf_scripts {
    /** @var string[] Fonts found for texts that helvetica cannot print, by style and text. */
    private array $scriptfonts = [];

    /**
     * Print a cell, in a font that has its letters.
     *
     * @param float $w
     * @param float $h
     * @param string $txt
     * @param mixed ...$more The rest of TCPDF's own arguments
     */
    public function Cell($w, $h = 0, $txt = '', ...$more) { // phpcs:ignore moodle.NamingConventions, moodle.Files.LineLength
        $font = $this->begin_script((string) $txt);
        parent::Cell($w, $h, $txt, ...$more);
        $this->end_script($font);
    }

    /**
     * Print a text of several lines, in a font that has its letters.
     *
     * @param float $w
     * @param float $h
     * @param string $txt
     * @param mixed ...$more The rest of TCPDF's own arguments
     * @return int Number of cells
     */
    public function MultiCell($w, $h, $txt, ...$more) { // phpcs:ignore moodle.NamingConventions, moodle.Files.LineLength
        $font = $this->begin_script((string) $txt);
        $cells = parent::MultiCell($w, $h, $txt, ...$more);
        $this->end_script($font);
        return $cells;
    }

    /**
     * The width of a text in the font it will be printed in.
     *
     * @param string $s
     * @param string $fontname
     * @param string $fontstyle
     * @param float $fontsize
     * @param bool $getarray
     * @return mixed
     */
    public function GetStringWidth($s, $fontname = '', $fontstyle = '', $fontsize = 0, $getarray = false) { // phpcs:ignore moodle.NamingConventions, moodle.Files.LineLength
        $current = $fontname === '';
        if (($current ? $this->getFontFamily() : $fontname) === 'helvetica') {
            $style = $current ? $this->getFontStyle() : $fontstyle;
            $font = $this->font_for((string) $s, $style);
            if ($font[0] !== 'helvetica') {
                [$fontname, $fontstyle] = $font;
                $fontsize = $current ? $this->getFontSizePt() : $fontsize;
            }
        }
        return parent::GetStringWidth($s, $fontname, $fontstyle, $fontsize, $getarray);
    }

    /**
     * Change to a font that has the letters of a text, when helvetica does not.
     *
     * @param string $text
     * @return array|null The family and style to go back to, null when nothing changed
     */
    private function begin_script(string $text): ?array {
        // TCPDF calls one of these methods from another, and the font is right by then.
        if ($this->getFontFamily() !== 'helvetica') {
            return null;
        }
        $was = ['helvetica', $this->getFontStyle()];
        $now = $this->font_for($text, $was[1]);
        if ($now === $was) {
            return null;
        }
        $this->SetFont($now[0], $now[1]);
        return $was;
    }

    /**
     * Go back to the font from before begin_script().
     *
     * @param array|null $font
     */
    private function end_script(?array $font): void {
        if ($font) {
            $this->SetFont($font[0], $font[1]);
        }
    }

    /**
     * The font and style for a text that is set in helvetica.
     *
     * @param string $text
     * @param string $style TCPDF style letters
     * @return array [family, style]
     */
    private function font_for(string $text, string $style): array {
        $western = mb_convert_encoding(mb_convert_encoding($text, 'Windows-1252', 'UTF-8'), 'UTF-8', 'Windows-1252');
        if ($western === $text) {
            return ['helvetica', $style];
        }
        // FreeSerif has Arabic in its upright faces only.
        $upright = str_replace('I', '', $style);
        $key = $upright . '|' . $text;
        if (!isset($this->scriptfonts[$key])) {
            $this->scriptfonts[$key] = $this->find_font($text, str_contains($style, 'B') ? 'B' : '');
        }
        $font = $this->scriptfonts[$key];
        return [$font, $font === 'freesans' ? $style : $upright];
    }

    /**
     * The first of Moodle's fonts that has every letter of a text.
     *
     * @param string $text
     * @param string $weight B or empty
     * @return string
     */
    private function find_font(string $text, string $weight): string {
        // These are not part of the file: the reader's own system has to have them.
        foreach (
            ['kozgopromedium' => '/[\p{Hiragana}\p{Katakana}]/u', 'hysmyeongjostdmedium' => '/\p{Hangul}/u',
                'stsongstdlight' => '/\p{Han}/u'] as $font => $script
        ) {
            if (preg_match($script, $text)) {
                return $font;
            }
        }
        foreach (['freesans', 'freeserif'] as $font) {
            $has = true;
            foreach (mb_str_split(preg_replace('/\s/u', '', $text)) as $letter) {
                if (!$this->isCharDefined(mb_ord($letter), $font, $weight)) {
                    $has = false;
                    break;
                }
            }
            if ($has) {
                return $font;
            }
        }
        return 'freeserif';
    }
}
