<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once __DIR__ . '/class-mcp-connect-adapter.php';
require_once dirname( __DIR__ ) . '/services/class-tour-participant-service.php';

/** Ends a tool with an answer for the assistant, from wherever it is. */
final class Community_Tour_MCP_Refusal extends RuntimeException {
    public function __construct( public readonly WP_Error $error ) {
        parent::__construct( $error->get_error_message() );
    }
}

/**
 * What narrows the tools beyond the rights of the person: the setting of the site and the scopes
 * that the person agreed to. Neither ever adds a right.
 */
class Community_Tour_MCP_Access {
    public const OPTION = 'ct_mcp_access';
    public const READ_ONLY = 'read';
    public const EVERYTHING = 'full';

    /** Whether to offer a tool to a person. Takes the number of the person, as MCP Connect asks before it changes the current user. */
    public static function allows( $tool, $user_id ) {
        if ( self::is_read_only() && ! $tool['annotations']['readOnlyHint'] ) {
            return false;
        }

        return match ( $tool['for'] ) {
            'administrators' => user_can( $user_id, 'manage_options' ),
            'organisers'     => Community_Tour_Tour_Participant_Service::user_edits_a_tour( $user_id ),
            'creators'       => Community_Tour_Tour_Participant_Service::can_create_tours( $user_id ),
            default          => true,
        };
    }

    public static function is_read_only() {
        return self::READ_ONLY === get_option( self::OPTION, self::EVERYTHING );
    }

    /**
     * @return true|WP_Error
     */
    public static function check( $name, $tool, $arguments ) {
        if ( self::is_read_only() && ! $tool['annotations']['readOnlyHint'] ) {
            return new WP_Error( 'read_only', 'On this website, assistants may only read. An administrator can change this in the settings of the tours.', array( 'status' => 403 ) );
        }

        return Community_Tour_MCP_Connect_Adapter::admit( $name, $arguments );
    }

    /**
     * Stops here unless the person has agreed, and says what would happen.
     *
     * @param string $would   In our own words only. A name or title could pretend to be part of them, so those belong in $details.
     * @return array|null The answer to give, or null to go on.
     */
    public static function ask_first( $arguments, $would, $details = array() ) {
        return ! empty( $arguments['confirm'] ) ? null : array(
            'needs_confirmation' => true,
            'would'              => $would,
            'next'               => 'Nothing has been changed. If the person agrees, call the tool again with the same arguments and confirm: true.',
        ) + $details;
    }

    /**
     * Asks first if saving texts of a tour has an effect on others.
     *
     * @param string $also What else would happen, if anything.
     */
    public static function ask_about_texts( $arguments, $opens_documents, $also = '', $details = array() ) {
        $consequences = array_keys( array_filter( array(
            $also => '' !== $also,
            'Open a document to people without a login.' => $opens_documents,
            'Send a message to everybody these texts mention for the first time.' => ! empty( $arguments['notify_mentioned'] ),
        ) ) );

        return $consequences ? self::ask_first( $arguments, implode( ' ', $consequences ), $details ) : null;
    }

    /**
     * Does something once, although an assistant that got no answer asks again. Only for what has no
     * revision that would stop the second time.
     *
     * @param callable $is_there Takes the earlier result and says whether it still exists. Without it, somebody may want it anew.
     */
    public static function once( $name, $arguments, callable $do, callable $is_there ) {
        global $wpdb;
        $key = 'ct_mcp_' . md5( get_current_user_id() . $name . wp_json_encode( $arguments ) );
        // The second of two equal calls waits for the first.
        if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 20)', $key ) ) ) {
            self::refuse( 'still_running', 'The same call is still running. Look in a minute whether it has worked.', 409 );
        }
        try {
            $earlier = get_transient( $key );
            if ( is_array( $earlier ) && $is_there( $earlier ) ) {
                return array( 'already_done' => true ) + $earlier;
            }
            $result = $do();
            set_transient( $key, $result, 10 * MINUTE_IN_SECONDS );

            return $result;
        } finally {
            $wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $key ) );
        }
    }

    public static function check_date( $date ) {
        if ( '' !== $date && ! wp_checkdate( (int) substr( $date, 5, 2 ), (int) substr( $date, 8, 2 ), (int) substr( $date, 0, 4 ), $date ) ) {
            self::refuse( 'unknown_date', "There is no such date: {$date}." );
        }
    }

    /**
     * Saves texts of a tour without a message to people they mention, unless that is wanted.
     *
     * @return array What the API answers.
     */
    public static function save_quietly( $arguments, callable $save ) {
        return self::must( empty( $arguments['notify_mentioned'] ) ? Community_Tour_Tour_Mention_Queue::without_messages( $save ) : $save() );
    }

    /** Hands on the value, or ends the tool with the error. */
    public static function must( $value ) {
        if ( is_wp_error( $value ) ) {
            throw new Community_Tour_MCP_Refusal( $value );
        }

        return $value;
    }

    /** @return never */
    public static function refuse( $code, $message, $status = 400 ) {
        throw new Community_Tour_MCP_Refusal( new WP_Error( $code, $message, array( 'status' => $status ) ) );
    }
}
