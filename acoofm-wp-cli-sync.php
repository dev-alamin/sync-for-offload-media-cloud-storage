<?php
/**
 * Plugin Name: ACOOFM WP-CLI Sync
 * Description: Adds `wp acoofm sync` / `wp acoofm status` WP-CLI commands to trigger bulk offload of existing media for the "Offload Media - Cloud Storage" plugin by Acowebs (wordpress.org slug: offload-media-cloud-storage), without touching a UI button.
 * Author: Alamin (dev-alamin)
 * License: GPL-2.0-or-later
 *
 * WHY THIS EXISTS
 * ----------------
 * The free version of Offload Media - Cloud Storage only offloads media
 * on new upload (hooked to `wp_update_attachment_metadata` /
 * `wp_generate_attachment_metadata`). There's no built-in bulk-offload
 * trigger for existing libraries and no WP-CLI command shipped. This
 * re-fires the exact same core hook the plugin already listens to, so
 * existing attachments go through the plugin's real, unmodified offload
 * logic - same prefix handling, same per-size uploads, same DB
 * bookkeeping - just triggered on demand (cron, CI/CD post-deploy step,
 * or manually) instead of waiting for a fresh upload.
 *
 * PLATFORM INDEPENDENCE
 * ----------------------
 * This never calls provider-specific code (no S3/DO/R2/MinIO/Google
 * classes touched directly). It only fires a WordPress core hook the
 * plugin already handles internally regardless of which of its five
 * service backends is active. provider/bucket/region are read from the
 * plugin's own `wp_acoofm_items` table (or passed explicitly via flags),
 * never assumed.
 *
 * REQUIREMENTS
 * -------------
 * - WP-CLI
 * - "Offload Media - Cloud Storage" (Acowebs) plugin active and connected
 * - PHP 7.4+
 *
 * INSTALL
 * --------
 * Drop this file into wp-content/mu-plugins/. No activation needed.
 *
 * USAGE
 * ------
 *   wp acoofm status
 *   wp acoofm sync
 *   wp acoofm sync --limit=100
 *   wp acoofm sync --dry-run
 *
 *   # Fresh site with zero offloads yet (table empty, nothing to
 *   # auto-detect from) - offload one file via the plugin's UI first,
 *   # or specify explicitly:
 *   wp acoofm sync --provider=ocean --bucket=my-bucket --region=lon1
 *   wp acoofm status --provider=ocean --bucket=my-bucket --region=lon1
 */

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
    return;
}

/**
 * Resolves provider/bucket/region either from explicit CLI flags or by
 * inspecting an existing row in the plugin's own items table.
 */
function acoofm_cli_resolve_target( array $assoc_args = [] ): array {
    global $wpdb;

    if ( ! defined( 'ACOOFM_ITEM_TABLE' ) ) {
        WP_CLI::error( 'ACOOFM_ITEM_TABLE not defined - is the "Offload Media - Cloud Storage" plugin active?' );
    }

    if ( isset( $assoc_args['provider'], $assoc_args['bucket'], $assoc_args['region'] ) ) {
        return [
            'provider' => $assoc_args['provider'],
            'bucket'   => $assoc_args['bucket'],
            'region'   => $assoc_args['region'],
        ];
    }

    $row = $wpdb->get_row( 'SELECT provider, bucket, region FROM ' . ACOOFM_ITEM_TABLE . ' LIMIT 1', ARRAY_A );

    if ( ! $row ) {
        WP_CLI::error(
            'No rows in ' . ACOOFM_ITEM_TABLE . ' yet, so provider/bucket/region can\'t be auto-detected. ' .
            'Either offload one file via the plugin UI first, or pass --provider=... --bucket=... --region=... explicitly.'
        );
    }

    return $row;
}

function acoofm_cli_pending_ids( array $target, int $limit = 0 ): array {
    global $wpdb;

    $sql = "SELECT p.ID FROM {$wpdb->posts} p
        LEFT JOIN " . ACOOFM_ITEM_TABLE . " a
            ON a.source_id = p.ID AND a.provider = %s AND a.bucket = %s AND a.region = %s
        WHERE p.post_type = 'attachment'
        AND a.id IS NULL
        ORDER BY p.ID ASC";

    if ( $limit > 0 ) {
        $sql .= $wpdb->prepare( ' LIMIT %d', $limit );
    }

    return array_map( 'intval', $wpdb->get_col( $wpdb->prepare( $sql, $target['provider'], $target['bucket'], $target['region'] ) ) );
}

WP_CLI::add_command( 'acoofm sync', function ( $args, $assoc_args ) {
    $limit   = isset( $assoc_args['limit'] ) ? (int) $assoc_args['limit'] : 0;
    $dry_run = isset( $assoc_args['dry-run'] );

    $target = acoofm_cli_resolve_target( $assoc_args );
    $ids    = acoofm_cli_pending_ids( $target, $limit );
    $total  = count( $ids );

    if ( $total === 0 ) {
        WP_CLI::success( 'Nothing pending - all attachments already offloaded.' );
        return;
    }

    if ( $dry_run ) {
        WP_CLI::log( "{$total} attachments would be offloaded (dry run, nothing sent)." );
        return;
    }

    $progress = \WP_CLI\Utils\make_progress_bar( 'Offloading media', $total );
    $failed   = [];

    foreach ( $ids as $id ) {
        $file = get_attached_file( $id );

        if ( ! $file || ! file_exists( $file ) ) {
            $failed[] = $id;
            $progress->tick();
            continue;
        }

        $metadata = wp_get_attachment_metadata( $id );

        if ( ! $metadata ) {
            require_once ABSPATH . 'wp-admin/includes/image.php';
            $metadata = wp_generate_attachment_metadata( $id, $file );
        }

        // Triggers the plugin's own offload logic via the same core
        // hook it already listens to for regular uploads.
        wp_update_attachment_metadata( $id, $metadata );

        $progress->tick();
    }

    $progress->finish();

    if ( $failed ) {
        WP_CLI::warning( 'Files missing on disk for IDs: ' . implode( ', ', $failed ) );
    }

    WP_CLI::success( "Processed {$total} attachments." );
} );

WP_CLI::add_command( 'acoofm status', function ( $args, $assoc_args ) {
    global $wpdb;

    $target = acoofm_cli_resolve_target( $assoc_args );

    $total_attachments = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'attachment'" );
    $offloaded = (int) $wpdb->get_var( $wpdb->prepare(
        'SELECT COUNT(*) FROM ' . ACOOFM_ITEM_TABLE . ' WHERE provider = %s AND bucket = %s AND region = %s',
        $target['provider'],
        $target['bucket'],
        $target['region']
    ) );

    WP_CLI::log( "Provider: {$target['provider']}  Bucket: {$target['bucket']}  Region: {$target['region']}" );
    WP_CLI::log( "Offloaded: {$offloaded} / {$total_attachments}" );

    if ( $total_attachments > 0 ) {
        $pct = round( ( $offloaded / $total_attachments ) * 100, 1 );
        WP_CLI::log( "Progress: {$pct}%" );
    }
} );
