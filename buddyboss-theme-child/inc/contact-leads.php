<?php
/**
 * The contact register stores only a local number, original UTC time and delivery state.
 * Contact fields stay in the existing email. Suite receives only confirmed mail handoffs.
 */

namespace SampreShan\ContactLeads;

defined( 'ABSPATH' ) || exit;

const TASK = 'sp_contact_lead_dispatch';
const ROUTE = '/api/public/site-events/sampreshan';
const SCHEMA = 'sp_contact_register_version';

function table(): string {
    global $wpdb;
    return $wpdb->prefix . 'sp_contact_register';
}

function installed(): bool {
    return '1' === get_option( SCHEMA, '' );
}

function install(): void {
    global $wpdb;
    $table = table();
    $ok = $wpdb->query( "CREATE TABLE IF NOT EXISTS {$table} (
        id bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY,
        created_utc datetime NOT NULL,
        event_id char(36) NOT NULL,
        submission char(64) DEFAULT NULL,
        UNIQUE KEY submission (submission),
        delivery varchar(16) NOT NULL,
        attempts int unsigned NOT NULL DEFAULT 0,
        due bigint unsigned NOT NULL DEFAULT 0,
        last_http smallint unsigned NOT NULL DEFAULT 0,
        UNIQUE KEY event_id (event_id),
        KEY queue (delivery,due)
    ) " . $wpdb->get_charset_collate() );
    if ( false === $ok ) {
        throw new \RuntimeException( 'Contact register unavailable.' );
    }
    update_option( SCHEMA, '1', false );
}

function origin_matches(): bool {
    return 'production' === wp_get_environment_type()
        && 'https://sampreshan.tech' === untrailingslashit( (string) get_option( 'home' ) )
        && 'https://sampreshan.tech' === untrailingslashit( (string) get_option( 'siteurl' ) );
}

/** Do not block ordinary contact mail if the optional metadata store is unavailable. */
function reserve( string $token = '' ): int {
    global $wpdb;
    if ( ! installed() || ! origin_matches() ) {
        return 0;
    }
    // A browser-generated submission token survives a double-click and a POST replay.
    // Cached pages and old forms never share a server-rendered token.
    if ( wp_is_uuid( $token, 4 ) ) {
        $table = table();
        $submission = hash( 'sha256', $token );
        $ok = $wpdb->query( $wpdb->prepare(
            "INSERT INTO {$table} (created_utc,event_id,submission,delivery) VALUES (%s,%s,%s,'mail_pending')
             ON DUPLICATE KEY UPDATE id=id",
            gmdate( 'Y-m-d H:i:s' ), wp_generate_uuid4(), $submission
        ) );
        if ( 1 === $ok ) {
            return (int) $wpdb->insert_id;
        }
        if ( 0 === $ok ) {
            $row = $wpdb->get_row( $wpdb->prepare(
                "SELECT id,delivery FROM {$table} WHERE submission=%s", $submission
            ) );
            if ( $row && 'mail_failed' === $row->delivery ) {
                $claimed = $wpdb->update( $table, array( 'delivery' => 'mail_pending' ),
                    array( 'id' => $row->id, 'delivery' => 'mail_failed' ) );
                return 1 === $claimed ? (int) $row->id : -2;
            }
            return ! $row || 'mail_pending' === $row->delivery ? -2 : -1;
        }
        error_log( 'Contact register write failed. Check the source mail handoff.' );
        return 0;
    }
    $ok = $wpdb->insert( table(), array(
        'created_utc' => gmdate( 'Y-m-d H:i:s' ),
        'event_id'    => wp_generate_uuid4(),
        'delivery'    => 'mail_pending',
    ) );
    if ( 1 !== $ok ) {
        error_log( 'Contact register write failed. Check the source mail handoff.' );
        return 0;
    }
    return (int) $wpdb->insert_id;
}

function handoff( int $id, bool $sent ): void {
    global $wpdb;
    if ( $id < 1 ) {
        return;
    }
    $updated = $wpdb->update( table(), array( 'delivery' => $sent ? 'queued' : 'mail_failed' ),
        array( 'id' => $id, 'delivery' => 'mail_pending' ) );
    if ( 1 !== $updated ) {
        error_log( 'Contact register handoff could not be confirmed. Check pending rows.' );
    }
}

function key_pair(): ?array {
    if ( ! installed() || ! origin_matches() || '1' !== getenv( 'SUITE_SAMPRESHAN_CONTACT_ENABLED' ) ) {
        return null;
    }
    if ( ! preg_match( '/^([a-z0-9-]{1,32}):([A-Za-z0-9_-]{43,})$/D', (string) getenv( 'SUITE_SAMPRESHAN_HOOK_KEY' ), $match ) ) {
        return null;
    }
    return array( $match[1], $match[2] );
}

function dispatch( object $row ): void {
    global $wpdb;
    $key = key_pair();
    if ( ! $key ) {
        return;
    }
    $id    = (int) $row->id;
    $now   = time();
    $table = table();
    $claim = $wpdb->query( $wpdb->prepare(
        "UPDATE {$table} SET due=%d WHERE id=%d AND event_id=%s AND delivery='queued' AND due<=%d",
        $now + 90, $id, $row->event_id, $now
    ) );
    if ( 1 !== $claim ) {
        return;
    }
    $date = str_replace( ' ', 'T', $row->created_utc ) . 'Z';
    $body = wp_json_encode( array(
        'v' => 1, 'source' => 'sampreshan', 'event_id' => $row->event_id,
        'type' => 'lead.intake.snapshot', 'occurred_at' => $date,
        'object' => array( 'ref' => 'sampreshan:lead:contact:' . $id, 'revision' => 1 ),
        'data' => array( 'status' => 'received', 'created_at' => $date ),
    ), JSON_UNESCAPED_SLASHES );
    $signed = implode( "\n", array( 'v1', $now, 'POST', ROUTE, $row->event_id, hash( 'sha256', $body ) ) );
    $response = wp_safe_remote_post( 'https://suite.shivbodhtrust.org' . ROUTE, array(
        'redirection' => 0, 'timeout' => 5, 'limit_response_size' => 2048,
        'headers' => array(
            'Content-Type' => 'application/json',
            'X-SB-Key-Id' => $key[0],
            'X-SB-Timestamp' => (string) $now,
            'X-SB-Event-Id' => $row->event_id,
            'X-SB-Signature' => 'v1=' . hash_hmac( 'sha256', $signed, $key[1] ),
        ),
        'body' => $body,
    ) );
    $code     = (int) wp_remote_retrieve_response_code( $response );
    $result   = json_decode( wp_remote_retrieve_body( $response ), true )['status'] ?? '';
    $attempts = (int) $row->attempts + 1;
    $delivery = 'queued';
    if ( 200 === $code && in_array( $result, array( 'accepted', 'duplicate' ), true ) ) {
        $delivery = 'sent';
    } elseif ( 202 === $code && 'dead_letter' === $result ) {
        $delivery = 'remote_dead';
    } elseif ( ( 200 === $code && 'stale' === $result ) || 409 === $code ) {
        $delivery = 'conflict';
    } elseif ( in_array( $code, array( 400, 413, 415 ), true ) ) {
        $delivery = 'review';
    }
    $delay = max( min( 3600, 60 * ( 2 ** min( 6, $attempts - 1 ) ) ),
        min( 86400, (int) wp_remote_retrieve_header( $response, 'retry-after' ) ) );
    $wpdb->update( $table, array(
        'delivery' => $delivery, 'due' => $now + $delay, 'attempts' => $attempts, 'last_http' => $code,
    ), array( 'id' => $id, 'event_id' => $row->event_id, 'delivery' => 'queued', 'due' => $now + 90 ) );
}

function drain(): void {
    global $wpdb;
    if ( ! key_pair() ) {
        return;
    }
    $table = table();
    $rows = $wpdb->get_results( $wpdb->prepare(
        "SELECT * FROM {$table} WHERE delivery='queued' AND due<=%d ORDER BY due,id LIMIT 10", time()
    ) );
    $until = microtime( true ) + 15;
    foreach ( $rows as $row ) {
        if ( microtime( true ) >= $until ) {
            break;
        }
        dispatch( $row );
    }
}

add_action( TASK, __NAMESPACE__ . '\\drain' );
add_filter( 'cron_schedules', static function ( $schedules ) {
    $schedules['sp_contact_minute'] = array( 'interval' => 60, 'display' => 'Contact updates' );
    return $schedules;
} );
add_action( 'init', static function () {
    if ( key_pair() && ! wp_next_scheduled( TASK ) ) {
        wp_schedule_event( time() + 60, 'sp_contact_minute', TASK );
    }
} );

if ( defined( 'WP_CLI' ) && WP_CLI ) {
    \WP_CLI::add_command( 'sp-contact install', __NAMESPACE__ . '\\install' );
    \WP_CLI::add_command( 'sp-contact inspect', static function ( $args ) {
        global $wpdb;
        if ( ! installed() || ! preg_match( '/^[1-9][0-9]{0,17}$/D', $args[0] ?? '' ) ) {
            \WP_CLI::error( 'Specify one installed contact reference.' );
        }
        $table = table();
        $row = $wpdb->get_row( $wpdb->prepare(
            "SELECT id,created_utc,delivery,attempts,last_http FROM {$table} WHERE id=%d", $args[0]
        ) );
        if ( ! $row ) {
            \WP_CLI::error( 'Contact reference unavailable.' );
        }
        \WP_CLI::line( wp_json_encode( $row ) );
    } );
    // Only an identified handoff or a reviewed rejection can be resumed. Never resend email.
    \WP_CLI::add_command( 'sp-contact reconcile', static function ( $args, $flags ) {
        global $wpdb;
        $confirm = true === ( $flags['confirm-mail-handoff'] ?? false );
        $retry   = true === ( $flags['retry-reviewed'] ?? false );
        if ( ! installed() || ! origin_matches() || $confirm === $retry
            || ! preg_match( '/^[1-9][0-9]{0,17}$/D', $args[0] ?? '' ) || count( $args ) !== 1 ) {
            \WP_CLI::error( 'Specify one reference and either --confirm-mail-handoff or --retry-reviewed.' );
        }
        $updated = $wpdb->update( table(), array( 'delivery' => 'queued', 'due' => 0 ),
            array( 'id' => (int) $args[0], 'delivery' => $confirm ? 'mail_pending' : 'review' ) );
        if ( 1 !== $updated ) {
            \WP_CLI::error( 'Reference not eligible for this operation.' );
        }
        \WP_CLI::success( 'One contact queued.' );
    } );
    \WP_CLI::add_command( 'sp-contact status', static function () {
        global $wpdb;
        if ( ! installed() ) {
            \WP_CLI::line( 'Contact register not installed.' );
            return;
        }
        $table = table();
        \WP_CLI::line( key_pair() ? 'Delivery enabled' : 'Delivery paused' );
        $counts = $wpdb->get_results(
            "SELECT DATE(created_utc) AS utc_day, delivery,last_http,COUNT(*) AS records
             FROM {$table} GROUP BY utc_day,delivery,last_http ORDER BY utc_day DESC LIMIT 100"
        );
        if ( $wpdb->last_error ) {
            \WP_CLI::error( 'Register read failed.' );
        }
        \WP_CLI::line( wp_json_encode( $counts ) );
    } );
}
