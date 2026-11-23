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

/**
 * Language catalogue for the public registration picker.
 *
 * Each language's own name and its "Choose your language" line are data, not
 * interface text: they are shown in that language whatever the site's
 * language is. Non-ASCII letters are written as \u{...} escapes to keep the
 * source ASCII.
 *
 * @package    local_meetinghouse_register
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace local_meetinghouse_register\local;

/**
 * Language catalog for the public registration picker.
 */
class languages {
    /**
     * Full catalogue. Key is the internal language code used in the ?lang= parameter.
     * moodle is the Moodle lang code to force for the form (empty falls back to English UI).
     */
    public static function all() {
        return [
            'es' => ['english' => 'Spanish', 'autonym' => "Espa\u{F1}ol", 'tagline' => 'Elige tu idioma', 'moodle' => 'es',
                'rtl' => 0, 'tier' => 'top'],
            'pt' => ['english' => 'Portuguese', 'autonym' => "Portugu\u{EA}s", 'tagline' => 'Escolha o seu idioma',
                'moodle' => 'pt_br', 'rtl' => 0, 'tier' => 'top'],
            'ht' => ['english' => 'Haitian Creole', 'autonym' => 'Kreyol Ayisyen', 'tagline' => 'Chwazi lang ou', 'moodle' => 'ht',
                'rtl' => 0, 'tier' => 'top'],
            'zh' => ['english' => 'Chinese', 'autonym' => "\u{4E2D}\u{6587}",
                'tagline' => "\u{9009}\u{62E9}\u{60A8}\u{7684}\u{8BED}\u{8A00}", 'moodle' => 'zh_cn', 'rtl' => 0, 'tier' => 'top'],
            'vi' => ['english' => 'Vietnamese', 'autonym' => "Ti\u{1EBF}ng Vi\u{1EC7}t",
                'tagline' => "Ch\u{1ECD}n ng\u{F4}n ng\u{1EEF} c\u{1EE7}a b\u{1EA1}n", 'moodle' => 'vi', 'rtl' => 0,
                'tier' => 'top'],
            'ar' => ['english' => 'Arabic', 'autonym' => "\u{627}\u{644}\u{639}\u{631}\u{628}\u{64A}\u{629}",
                'tagline' => "\u{627}\u{62E}\u{62A}\u{631} \u{644}\u{63A}\u{62A}\u{643}", 'moodle' => 'ar', 'rtl' => 1,
                'tier' => 'top'],
            'km' => ['english' => 'Khmer', 'autonym' => "\u{1797}\u{17B6}\u{179F}\u{17B6}\u{1781}\u{17D2}\u{1798}\u{17C2}\u{179A}",
                'tagline' => "\u{1787}\u{17D2}\u{179A}\u{17BE}\u{179F}\u{179A}\u{17BE}\u{179F}\u{200B}\u{1797}\u{17B6}\u{179F}"
                    . "\u{17B6}\u{179A}\u{1794}\u{179F}\u{17CB}\u{17A2}\u{17D2}\u{1793}\u{1780}",
                'moodle' => 'km', 'rtl' => 0, 'tier' => 'common'],
            'fr' => ['english' => 'French', 'autonym' => "Fran\u{E7}ais", 'tagline' => 'Choisissez votre langue', 'moodle' => 'fr',
                'rtl' => 0, 'tier' => 'common'],
            'ru' => ['english' => 'Russian', 'autonym' => "\u{420}\u{443}\u{441}\u{441}\u{43A}\u{438}\u{439}",
                'tagline' => "\u{412}\u{44B}\u{431}\u{435}\u{440}\u{438}\u{442}\u{435} \u{432}\u{430}\u{448} "
                    . "\u{44F}\u{437}\u{44B}\u{43A}",
                'moodle' => 'ru', 'rtl' => 0, 'tier' => 'common'],
            'uk' => ['english' => 'Ukrainian',
                'autonym' => "\u{423}\u{43A}\u{440}\u{430}\u{457}\u{43D}\u{441}\u{44C}\u{43A}\u{430}",
                'tagline' => "\u{412}\u{438}\u{431}\u{435}\u{440}\u{456}\u{442}\u{44C} \u{441}\u{432}\u{43E}\u{44E} "
                    . "\u{43C}\u{43E}\u{432}\u{443}",
                'moodle' => 'uk', 'rtl' => 0, 'tier' => 'common'],
            'so' => ['english' => 'Somali', 'autonym' => 'Soomaali', 'tagline' => 'Dooro luqaddaada', 'moodle' => 'so', 'rtl' => 0,
                'tier' => 'common'],
            'sw' => ['english' => 'Swahili', 'autonym' => 'Kiswahili', 'tagline' => 'Chagua lugha yako', 'moodle' => 'sw',
                'rtl' => 0, 'tier' => 'common'],
            'ne' => ['english' => 'Nepali', 'autonym' => "\u{928}\u{947}\u{92A}\u{93E}\u{932}\u{940}",
                'tagline' => "\u{906}\u{92B}\u{94D}\u{928}\u{94B} \u{92D}\u{93E}\u{937}\u{93E} "
                    . "\u{91B}\u{93E}\u{928}\u{94D}\u{928}\u{941}\u{939}\u{94B}\u{938}\u{94D}",
                'moodle' => 'ne', 'rtl' => 0, 'tier' => 'common'],
            'fa' => ['english' => 'Dari / Persian', 'autonym' => "\u{62F}\u{631}\u{6CC}",
                'tagline' => "\u{632}\u{628}\u{627}\u{646} \u{62E}\u{648}\u{62F} \u{631}\u{627} "
                    . "\u{627}\u{646}\u{62A}\u{62E}\u{627}\u{628} \u{6A9}\u{646}\u{6CC}\u{62F}",
                'moodle' => 'fa', 'rtl' => 1, 'tier' => 'common'],
            'ps' => ['english' => 'Pashto', 'autonym' => "\u{67E}\u{69A}\u{62A}\u{648}",
                'tagline' => "\u{62E}\u{67E}\u{644}\u{647} \u{698}\u{628}\u{647} \u{648}\u{67C}\u{627}\u{6A9}\u{626}",
                'moodle' => 'ps', 'rtl' => 1, 'tier' => 'common'],
            'bn' => ['english' => 'Bengali', 'autonym' => "\u{9AC}\u{9BE}\u{982}\u{9B2}\u{9BE}",
                'tagline' => "\u{986}\u{9AA}\u{9A8}\u{9BE}\u{9B0} \u{9AD}\u{9BE}\u{9B7}\u{9BE} "
                    . "\u{9A8}\u{9BF}\u{9B0}\u{9CD}\u{9AC}\u{9BE}\u{99A}\u{9A8} \u{995}\u{9B0}\u{9C1}\u{9A8}",
                'moodle' => 'bn', 'rtl' => 0, 'tier' => 'common'],
            'hi' => ['english' => 'Hindi', 'autonym' => "\u{939}\u{93F}\u{928}\u{94D}\u{926}\u{940}",
                'tagline' => "\u{905}\u{92A}\u{928}\u{940} \u{92D}\u{93E}\u{937}\u{93E} \u{91A}\u{941}\u{928}\u{947}\u{902}",
                'moodle' => 'hi', 'rtl' => 0, 'tier' => 'common'],
            'ko' => ['english' => 'Korean', 'autonym' => "\u{D55C}\u{AD6D}\u{C5B4}",
                'tagline' => "\u{C5B8}\u{C5B4}\u{B97C} \u{C120}\u{D0DD}\u{D558}\u{C138}\u{C694}", 'moodle' => 'ko', 'rtl' => 0,
                'tier' => 'common'],
            'ja' => ['english' => 'Japanese', 'autonym' => "\u{65E5}\u{672C}\u{8A9E}",
                'tagline' => "\u{8A00}\u{8A9E}\u{3092}\u{9078}\u{629E}\u{3057}\u{3066}\u{304F}\u{3060}\u{3055}\u{3044}",
                'moodle' => 'ja', 'rtl' => 0, 'tier' => 'common'],
            'th' => ['english' => 'Thai', 'autonym' => "\u{E20}\u{E32}\u{E29}\u{E32}\u{E44}\u{E17}\u{E22}",
                'tagline' => "\u{E40}\u{E25}\u{E37}\u{E2D}\u{E01}\u{E20}\u{E32}\u{E29}\u{E32}\u{E02}\u{E2D}\u{E07}\u{E04}\u{E38}"
                    . "\u{E13}",
                'moodle' => 'th', 'rtl' => 0, 'tier' => 'common'],
            'tl' => ['english' => 'Tagalog', 'autonym' => 'Tagalog', 'tagline' => 'Piliin ang iyong wika', 'moodle' => 'tl',
                'rtl' => 0, 'tier' => 'common'],
            'am' => ['english' => 'Amharic', 'autonym' => "\u{12A0}\u{121B}\u{122D}\u{129B}",
                'tagline' => "\u{124B}\u{1295}\u{124B}\u{12CE}\u{1295} \u{12ED}\u{121D}\u{1228}\u{1321}", 'moodle' => 'am',
                'rtl' => 0, 'tier' => 'common'],
            'ti' => ['english' => 'Tigrinya', 'autonym' => "\u{1275}\u{130D}\u{122D}\u{129B}",
                'tagline' => "\u{124B}\u{1295}\u{124B}\u{12BD}\u{121D} \u{121D}\u{1228}\u{1338}", 'moodle' => 'ti', 'rtl' => 0,
                'tier' => 'common'],
            'rw' => ['english' => 'Kinyarwanda', 'autonym' => 'Ikinyarwanda', 'tagline' => 'Hitamo ururimi rwawe', 'moodle' => '',
                'rtl' => 0, 'tier' => 'common'],
            'my' => ['english' => 'Burmese', 'autonym' => "\u{1019}\u{103C}\u{1014}\u{103A}\u{1019}\u{102C}",
                'tagline' => "\u{101E}\u{1004}\u{1037}\u{103A}\u{1018}\u{102C}\u{101E}\u{102C}\u{1005}\u{1000}\u{102C}\u{1038}"
                    . "\u{1000}\u{102D}\u{102F} \u{101B}\u{103D}\u{1031}\u{1038}\u{1001}\u{103B}\u{101A}\u{103A}\u{1015}\u{102B}",
                'moodle' => 'my', 'rtl' => 0, 'tier' => 'common'],
            'ln' => ['english' => 'Lingala', 'autonym' => 'Lingala', 'tagline' => 'Pona monoko na yo', 'moodle' => '', 'rtl' => 0,
                'tier' => 'common'],
            'kea' => ['english' => 'Cape Verdean Creole', 'autonym' => 'Kabuverdianu', 'tagline' => 'Skoji bu lingua',
                'moodle' => '', 'rtl' => 0, 'tier' => 'common'],
            'tr' => ['english' => 'Turkish', 'autonym' => "T\u{FC}rk\u{E7}e", 'tagline' => "Dilinizi se\u{E7}in", 'moodle' => 'tr',
                'rtl' => 0, 'tier' => 'common'],
            'pl' => ['english' => 'Polish', 'autonym' => 'Polski', 'tagline' => "Wybierz sw\u{F3}j j\u{119}zyk", 'moodle' => 'pl',
                'rtl' => 0, 'tier' => 'common'],
            'it' => ['english' => 'Italian', 'autonym' => 'Italiano', 'tagline' => 'Scegli la tua lingua', 'moodle' => 'it',
                'rtl' => 0, 'tier' => 'common'],
            'de' => ['english' => 'German', 'autonym' => 'Deutsch', 'tagline' => "W\u{E4}hle deine Sprache", 'moodle' => 'de',
                'rtl' => 0, 'tier' => 'common'],
            'el' => ['english' => 'Greek', 'autonym' => "\u{395}\u{3BB}\u{3BB}\u{3B7}\u{3BD}\u{3B9}\u{3BA}\u{3AC}",
                'tagline' => "\u{395}\u{3C0}\u{3B9}\u{3BB}\u{3AD}\u{3BE}\u{3C4}\u{3B5} \u{3C4}\u{3B7} "
                    . "\u{3B3}\u{3BB}\u{3CE}\u{3C3}\u{3C3}\u{3B1} \u{3C3}\u{3B1}\u{3C2}",
                'moodle' => 'el', 'rtl' => 0, 'tier' => 'common'],
            'sq' => ['english' => 'Albanian', 'autonym' => 'Shqip', 'tagline' => "Zgjidhni gjuh\u{EB}n tuaj", 'moodle' => 'sq',
                'rtl' => 0, 'tier' => 'common'],
            'ur' => ['english' => 'Urdu', 'autonym' => "\u{627}\u{631}\u{62F}\u{648}",
                'tagline' => "\u{627}\u{67E}\u{646}\u{6CC} \u{632}\u{628}\u{627}\u{646} \u{645}\u{646}\u{62A}\u{62E}\u{628} "
                    . "\u{6A9}\u{631}\u{6CC}\u{6BA}",
                'moodle' => 'ur', 'rtl' => 1, 'tier' => 'common'],
            'wo' => ['english' => 'Wolof', 'autonym' => 'Wolof', 'tagline' => "T\u{E0}nn sa l\u{E0}kk", 'moodle' => '', 'rtl' => 0,
                'tier' => 'common'],
            'ak' => ['english' => 'Twi', 'autonym' => 'Twi', 'tagline' => 'Paw wo kasa', 'moodle' => '', 'rtl' => 0,
                'tier' => 'common'],
            'en' => ['english' => 'English', 'autonym' => 'English', 'tagline' => 'Choose your language', 'moodle' => 'en',
                'rtl' => 0, 'tier' => 'common'],
        ];
    }

    /**
     * Languages shown as large primary buttons.
     *
     * @return array
     */
    public static function top() {
        return array_filter(self::all(), function ($l) {
            return $l['tier'] === 'top';
        });
    }

    /**
     * Remaining languages shown in the column grid, alphabetized by English name.
     *
     * @return array
     */
    public static function common() {
        $list = array_filter(self::all(), function ($l) {
            return $l['tier'] === 'common';
        });
        uasort($list, function ($a, $b) {
            return strcasecmp($a['english'], $b['english']);
        });
        return $list;
    }

    /**
     * Return a single language definition or null.
     *
     * @param string $code Internal language code
     * @return array|null
     */
    public static function get($code) {
        $all = self::all();
        return isset($all[$code]) ? $all[$code] : null;
    }

    /**
     * Map an internal code to an installed Moodle lang code, or 'en'.
     *
     * @param string $code Internal language code
     * @return string
     */
    public static function moodle_code($code) {
        $l = self::get($code);
        if (!$l || $l['moodle'] === '') {
            return 'en';
        }
        $installed = get_string_manager()->get_list_of_translations();
        return isset($installed[$l['moodle']]) ? $l['moodle'] : 'en';
    }

    /**
     * A plugin string in the language the visitor picked.
     *
     * Read through the core string manager, so the string cache, language
     * customisation and installed language packs all apply. A language with
     * no installed pack, or with no translation of this plugin yet, reads in
     * English.
     *
     * @param string $id string identifier
     * @param string $lang internal language code from the picker
     * @param mixed $a substitution data: scalar, object, array, or null
     * @return string
     */
    public static function str($id, $lang, $a = null) {
        return get_string_manager()->get_string($id, 'local_meetinghouse_register', $a, self::moodle_code($lang));
    }
}
