<?php
// Fixture for scripts/tests/impact-map.test.sh (bcc-core). Not real code.

final class FxSlugs
{
    // Read cross-file by the bcc-trust route below.
    public const SLUG_PATTERN = '[a-z0-9-]+';
}

final class FxEvents
{
    public static function boot(): void
    {
        add_action('init', [self::class, 'onInit']);            // external: WordPress fires it
        add_action('fx_local_event', [self::class, 'onLocal']); // fired in this plugin only
    }

    public static function emit(string $kind, int $id): void
    {
        do_action('fx_core_event', $id);             // cross-plugin: bcc-search listens
        do_action('fx_local_event', $id);            // same plugin: not cross-plugin
        do_action('fx_' . $kind . '_changed', $id);  // dynamic name
    }
}
