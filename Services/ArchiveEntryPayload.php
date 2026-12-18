<?php

namespace Modules\AmeiseModule\Services;

/**
 * Baut aus einem gelesenen Archiveintrag den vollständigen Zustand für einen PATCH.
 *
 * Das UpdateArchiveRequestDto verlangt isPublic und isDeleted und lässt
 * tags/metadata/contracts/contractLines auf [] defaulten. Ein PATCH, der diese
 * Felder wegließe, würde Tags und Zuordnungen leeren. Deshalb wird der Eintrag
 * immer erst gelesen und der geänderte Vollzustand gesendet.
 */
class ArchiveEntryPayload
{
    /**
     * @param array $entry   Antwort von GET .../archive-entries/{id}
     * @param array $changes Nur die Felder, die sich ändern sollen
     */
    public static function fromEntry(array $entry, array $changes = []): array
    {
        $payload = [
            'archiveType' => $entry['type'] ?? null,
            'subject' => $entry['subject'] ?? null,
            'text' => $entry['text'] ?? null,
            'tags' => array_values((array) ($entry['tags'] ?? [])),
            'metadata' => self::metadata($entry['metadata'] ?? []),
            'contracts' => self::ids($entry['contracts'] ?? []),
            'contractLines' => self::ids($entry['contractLines'] ?? []),
            'requiresReview' => (bool) ($entry['requiresReview'] ?? false),
            'isPublic' => (bool) ($entry['isPublic'] ?? false),
            'isDeleted' => (bool) ($entry['isDeleted'] ?? false),
            'date' => $entry['date'] ?? null,
            'notifyBroker' => false,
        ];

        // Leere Strings sind für subject und text nicht zulässig (minLength 1).
        foreach (['subject', 'text'] as $field) {
            if (isset($payload[$field]) && trim((string) $payload[$field]) === '') {
                $payload[$field] = null;
            }
        }

        $payload = array_merge($payload, $changes);

        // Das UpdateArchiveRequestDto lehnt Zeichen außerhalb von Latin-1 mit
        // 422 ab (z. B. Emojis aus Signaturen), obwohl der Upload sie annimmt.
        foreach (['subject', 'text'] as $field) {
            if (isset($payload[$field])) {
                $payload[$field] = self::toLatin1Range((string) $payload[$field]);
                if (trim($payload[$field]) === '') {
                    $payload[$field] = null;
                }
            }
        }

        // Die API verlangt Vertrags-IDs als Ganzzahlen (ContractDto.id ist
        // integer); die Oberfläche liefert Strings. Sparten-IDs bleiben Strings.
        $payload['contracts'] = self::integerIds($payload['contracts'] ?? []);
        $payload['contractLines'] = self::stringIds($payload['contractLines'] ?? []);
        $payload['tags'] = self::stringIds($payload['tags'] ?? []);

        return $payload;
    }

    /**
     * Bytes 0x80–0x9F in Windows-1252 und ihre Unicode-Zeichen. Die übrigen
     * Bytes 0x80–0xFF entsprechen in Latin-1 dem gleichnamigen Codepunkt.
     */
    private const CP1252 = [
        "\u{20AC}" => "\x80", "\u{201A}" => "\x82", "\u{0192}" => "\x83", "\u{201E}" => "\x84",
        "\u{2026}" => "\x85", "\u{2020}" => "\x86", "\u{2021}" => "\x87", "\u{02C6}" => "\x88",
        "\u{2030}" => "\x89", "\u{0160}" => "\x8A", "\u{2039}" => "\x8B", "\u{0152}" => "\x8C",
        "\u{017D}" => "\x8E", "\u{2018}" => "\x91", "\u{2019}" => "\x92", "\u{201C}" => "\x93",
        "\u{201D}" => "\x94", "\u{2022}" => "\x95", "\u{2013}" => "\x96", "\u{2014}" => "\x97",
        "\u{02DC}" => "\x98", "\u{2122}" => "\x99", "\u{0161}" => "\x9A", "\u{203A}" => "\x9B",
        "\u{0153}" => "\x9C", "\u{017E}" => "\x9E", "\u{0178}" => "\x9F",
    ];

    /**
     * Bringt Text in den Bereich, den das UpdateArchiveRequestDto annimmt:
     * Latin-1 ohne Steuerzeichen außer Tab und Zeilenumbruch.
     */
    public static function toLatin1Range(string $value): string
    {
        $value = self::repairMojibake($value);

        $value = strtr($value, [
            "\u{2018}" => "'", "\u{2019}" => "'", "\u{201A}" => "'", "\u{2039}" => "'", "\u{203A}" => "'",
            "\u{201C}" => '"', "\u{201D}" => '"', "\u{201E}" => '"',
            "\u{2013}" => '-', "\u{2014}" => '-', "\u{2010}" => '-', "\u{2011}" => '-', "\u{2212}" => '-',
            "\u{2026}" => '...', "\u{2022}" => "\u{00B7}", "\u{20AC}" => 'EUR', "\u{2122}" => 'TM',
            "\u{2002}" => ' ', "\u{2003}" => ' ', "\u{2009}" => ' ', "\u{202F}" => ' ', "\u{2007}" => ' ',
            "\u{2028}" => "\n", "\u{2029}" => "\n",
        ]);

        // Alles oberhalb U+00FF (Emojis, Variantenselektoren, ZWJ) sowie die
        // Steuerzeichen C0 (außer Tab/CR/LF) und C1 (U+0080–U+009F). Letztere
        // liegen formal in Latin-1, werden von der API aber abgelehnt.
        $value = preg_replace('/[^\x{0009}\x{000A}\x{000D}\x{0020}-\x{007E}\x{00A0}-\x{00FF}]/u', '', $value);
        // Durch entfernte Symbole verwaiste Leerzeichen am Zeilenende kappen.
        $value = preg_replace('/[ \t]+(\r?\n|$)/', '$1', $value);

        return $value;
    }

    /**
     * Die Ameise speichert Emojis aus dem Upload teils doppelt kodiert: die
     * UTF-8-Bytes von 📱 (F0 9F 93 B1) als Windows-1252 gelesen ergeben
     * "ðŸ“±". Solche Folgen werden zurückverwandelt, damit das Zeichen danach
     * als Ganzes entfernt oder ersetzt wird statt Reste wie "ð"±" zu lassen.
     * Nur 4-Byte-Folgen (Emojis) und 3-Byte-Folgen mit E2 (Striche,
     * Anführungszeichen, Symbole), weil kürzere in deutschem Text auch
     * regulär vorkommen können.
     */
    private static function repairMojibake(string $value): string
    {
        $continuation = '[\x{0080}-\x{00BF}' . implode('', array_map(function ($char) {
            return sprintf('\x{%04X}', mb_ord($char, 'UTF-8'));
        }, array_keys(self::CP1252))) . ']';

        $pattern = '/[\x{00F0}-\x{00F4}]' . $continuation . '{3}|\x{00E2}' . $continuation . '{2}/u';

        $repaired = preg_replace_callback($pattern, function ($match) {
            $bytes = '';
            foreach (mb_str_split($match[0], 1, 'UTF-8') as $char) {
                $bytes .= self::CP1252[$char] ?? chr(mb_ord($char, 'UTF-8'));
            }

            return mb_check_encoding($bytes, 'UTF-8') ? $bytes : $match[0];
        }, $value);

        return $repaired ?? $value;
    }

    /**
     * @return int[]
     */
    private static function integerIds($items): array
    {
        $ids = [];
        foreach (self::ids($items) as $id) {
            if (is_numeric($id)) {
                $ids[] = (int) $id;
            }
        }

        return array_values(array_unique($ids, SORT_REGULAR));
    }

    /**
     * @return string[]
     */
    private static function stringIds($items): array
    {
        $ids = [];
        foreach (self::ids($items) as $id) {
            $id = (string) $id;
            if ($id !== '') {
                $ids[] = $id;
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * Verträge und Sparten kommen als Objekte zurück, erwartet werden nur die IDs.
     */
    private static function ids($items): array
    {
        $ids = [];
        foreach ((array) $items as $item) {
            if (is_array($item) && isset($item['id'])) {
                $ids[] = $item['id'];
            } elseif (is_scalar($item)) {
                $ids[] = $item;
            }
        }

        return $ids;
    }

    private static function metadata($items): array
    {
        $metadata = [];
        foreach ((array) $items as $item) {
            if (is_array($item) && isset($item['key'], $item['value'])) {
                $metadata[] = ['key' => $item['key'], 'value' => $item['value']];
            }
        }

        return $metadata;
    }
}
