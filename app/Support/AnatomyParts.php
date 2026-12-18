<?php

namespace App\Support;

/**
 * Component IDs of the mobile app's illustrated vehicle catalog.
 *
 * resources/ai/anatomy_part_ids.json is exported from the app's
 * parts_catalog.g.dart. Keep both in step when the catalog changes.
 */
final class AnatomyParts
{
    public const MAX_PER_FAULT = 4;

    private static ?array $ids = null;

    /** @return list<string> */
    public static function ids(): array
    {
        return self::$ids ??= json_decode((string) file_get_contents(resource_path('ai/anatomy_part_ids.json')), true, 4, JSON_THROW_ON_ERROR);
    }

    /** @return list<string> Known IDs only, without duplicates, in their original order. */
    public static function filter(mixed $ids): array
    {
        if (! is_array($ids)) {
            return [];
        }
        $known = array_flip(self::ids());
        $result = [];
        foreach ($ids as $id) {
            if (is_string($id) && isset($known[$id]) && ! in_array($id, $result, true)) {
                $result[] = $id;
            }
        }

        return array_slice($result, 0, self::MAX_PER_FAULT);
    }
}
