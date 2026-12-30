<?php
if ( ! defined( 'WPINC' ) ) die;

/**
 * Makes sure an enquiry reaches the CRM. Each one is kept in the site's own
 * database until the CRM says it has it: if there is no answer, or the CRM
 * answers with an error on its side, it is sent again for about 3 days.
 */
class Arthaleads_Queue {

    const HOOK     = 'arthaleads_send_waiting';
    const PREFIX   = 'arthaleads_q_';
    const DOWN_KEY = 'arthaleads_no_answer';

    // Seconds to wait before each new try. Never under 5 minutes: the CRM
    // ignores the same person for 2 to 3 minutes, as a form that fired twice.
    const DELAYS   = [ 300, 600, 1800, 7200, 21600, 43200, 86400, 86400 ];
    const PER_RUN  = 20;

    /** Keep the enquiry, then try to send it at once. */
    public static function add( $payload ) {
        $payload['submission_id'] = str_replace( '-', '', wp_generate_uuid4() );
        $payload['submitted_at']  = time();
        $row  = [ 'payload' => $payload, 'tries' => 0, 'next' => time() + self::DELAYS[0] ];
        $name = self::PREFIX . $payload['submission_id'];
        $kept = add_option( $name, $row, '', 'no' );

        // The CRM just failed to answer someone else: do not make this visitor wait too.
        if ( $kept && get_transient( self::DOWN_KEY ) ) {
            self::schedule( $row['next'] );
            return;
        }
        if ( self::post( $payload, 0, 5 ) ) {
            delete_option( $name );
            return;
        }
        set_transient( self::DOWN_KEY, 1, 60 );
        self::schedule( $row['next'] );
    }

    /** WP-Cron: send what is due. */
    public static function run() {
        $soonest = 0;
        $sent    = 0;
        $down    = false;
        foreach ( self::names() as $name ) {
            $row = get_option( $name );
            if ( ! is_array( $row ) || empty( $row['payload'] ) ) {
                delete_option( $name );
                continue;
            }
            if ( $row['next'] <= time() && ! $down && $sent < self::PER_RUN ) {
                $sent++;
                // The token may have been corrected in the settings since.
                $token = Arthaleads_Options::get( 'arthaleads_token' );
                if ( $token ) $row['payload']['token'] = $token;
                $row['tries']++;
                if ( self::post( $row['payload'], $row['tries'], 10 ) || $row['tries'] >= count( self::DELAYS ) ) {
                    delete_option( $name );
                    continue;
                }
                $down        = true; // no answer: the others wait for the next run
                $row['next'] = time() + self::DELAYS[ $row['tries'] ];
                update_option( $name, $row, 'no' );
            }
            $next    = max( $row['next'], time() + 60 );
            $soonest = $soonest ? min( $soonest, $next ) : $next;
        }
        if ( $soonest ) self::schedule( $soonest );
    }

    /** If the plan to send again was lost (a cleared cron, a moved site), make it again. */
    public static function ensure() {
        if ( ! wp_next_scheduled( self::HOOK ) && self::names() ) self::schedule( time() + 60 );
    }

    /** Plugin switched off: nothing runs, what waits is kept until it is switched on again. */
    public static function stop() {
        wp_clear_scheduled_hook( self::HOOK );
    }

    private static function schedule( $at ) {
        $planned = wp_next_scheduled( self::HOOK );
        if ( $planned && $planned <= $at ) return;
        if ( $planned ) wp_unschedule_event( $planned, self::HOOK );
        wp_schedule_single_event( $at, self::HOOK );
    }

    /**
     * True when it is finished with: the CRM itself says it has it, or says it can
     * never take it. Any other answer (a firewall page, a wrong token that may
     * still be corrected, an error) keeps the enquiry for the next try.
     */
    private static function post( $payload, $retry, $timeout ) {
        $payload['retry'] = $retry;
        $res = wp_remote_post( Arthaleads_Constants::API_WEBHOOK_URL, [
            'method'  => 'POST',
            'headers' => [ 'Content-Type' => 'application/json' ],
            'body'    => wp_json_encode( $payload ),
            'timeout' => $timeout,
        ] );
        if ( is_wp_error( $res ) ) return false;
        $code = (int) wp_remote_retrieve_response_code( $res );
        $body = json_decode( wp_remote_retrieve_body( $res ), true );
        if ( ! is_array( $body ) || ! isset( $body['success'] ) ) return false;
        return ( $code >= 200 && $code < 300 && true === $body['success'] ) || 400 === $code || 413 === $code;
    }

    private static function names() {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        return $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s ORDER BY option_id LIMIT 500", $wpdb->esc_like( self::PREFIX ) . '%' ) );
    }
}
