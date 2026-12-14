<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class NavigationOptions
{
    /** Keep this contract identical to the schema exported by the frontend's src/services/navigationOptionSchema.js. */
    private static function schema(): array
    {
        static $schema;
        return $schema ??= json_decode(file_get_contents(resource_path('navigationOptions.json')), true, 512, JSON_THROW_ON_ERROR);
    }

    public static function version(): int
    {
        return self::schema()['version'];
    }

    public static function defaults(): array
    {
        return array_map(static fn(array $rule) => $rule['default'], self::schema()['fields']);
    }

    public static function validated(array $values): array
    {
        $fields = self::schema()['fields'];
        // Earlier v1 editors submit all original fields but do not know the offset.
        $required = $fields;
        unset($required['guidance_local_north_offset_deg']);
        if (array_diff_key($values, $fields) || array_diff_key($required, $values)) {
            throw ValidationException::withMessages(['options' => 'Incomplete or unknown navigation options.']);
        }
        foreach ($values as $key => $value) {
            $rule = $fields[$key];
            if ((!is_int($value) && !is_float($value)) || !is_finite($value)
                || $value < $rule['min'] || $value > $rule['max']
                || ($rule['integer'] && floor($value) != $value)
                || (in_array($key, ['guidance_default_radius_m', 'guidance_local_north_offset_deg'], true)
                    && abs($value * 100 - round($value * 100)) > 1e-8)) {
                throw ValidationException::withMessages(["options.$key" => 'Invalid navigation option.']);
            }
            if ($rule['integer']) {
                $values[$key] = (int) $value;
            }
        }
        return $values;
    }

    public static function fromPolicy(array $stored): array
    {
        return ($stored['_options'] ?? []) + self::defaults();
    }

    public static function current(): array
    {
        $json = DB::table('routing_timing_settings')->where('singleton', true)->value('navigation_policy');
        return self::fromPolicy(json_decode($json ?: '{}', true, 512, JSON_THROW_ON_ERROR));
    }

    public static function floors(): array
    {
        $catalog = DB::table('routing_floors')->orderByDesc('sort_order')->pluck('floor')
            ->map(static fn($floor) => (int) $floor)->all();
        return [
            'map' => $catalog, 'culture' => $catalog,
            'guidance' => array_values(array_intersect($catalog, config('navigation_limits.guidance_floors'))),
            'share' => array_values(array_intersect($catalog, config('navigation_limits.share_floors'))),
        ];
    }

    public static function imageLimits(): array
    {
        $kb = max(0, (int) config('navigation_limits.guidance_image_max_kb'));
        foreach (['upload_max_filesize', 'post_max_size'] as $setting) {
            $bytes = ini_parse_quantity((string) ini_get($setting));
            if ($bytes > 0) $kb = min($kb, intdiv($bytes, 1024));
        }
        return ['max_kb' => $kb, 'max_images' => GuidancePointImageService::MAX_IMAGES,
            'extensions' => ['jpg', 'jpeg', 'png', 'webp']];
    }

    public static function guidance(): array
    {
        $options = self::current();
        $limits = self::imageLimits();
        $limits['max_kb'] = min($limits['max_kb'], $options['guidance_image_kb']);
        $limits['max_images'] = min($limits['max_images'], $options['guidance_max_images']);
        $limits['radius'] = $options['guidance_default_radius_m'];
        return $limits;
    }
}
