<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Short names for the parts of an input schema, so that the tools read like a table.
 */
class Community_Tour_MCP_Schema {
    public const READS = array( 'readOnlyHint' => true, 'openWorldHint' => false );
    /** Asks a service outside the site. */
    public const LOOKS_UP = array( 'readOnlyHint' => true, 'openWorldHint' => true );
    public const WRITES = array( 'readOnlyHint' => false, 'destructiveHint' => false, 'openWorldHint' => false );
    /** Deletes, replaces, reaches other people or lets more of them see something. */
    public const CONSEQUENCES = array( 'readOnlyHint' => false, 'destructiveHint' => true, 'openWorldHint' => false );

    public static function input( $properties, $required = array() ) {
        return array(
            'type'                 => 'object',
            'properties'           => $properties ? $properties : new stdClass(),
            'additionalProperties' => false,
        ) + ( $required ? array( 'required' => $required ) : array() );
    }

    public static function id( $description ) {
        return array( 'type' => 'integer', 'minimum' => 1, 'description' => $description );
    }

    public static function tour_id() {
        return self::id( 'The tour_id from tour_list.' );
    }

    public static function revision() {
        return array( 'type' => 'integer', 'minimum' => 0, 'description' => 'The revision from tour_get or from the last change. If somebody else has changed the tour since, nothing is saved and the answer is tour_changed.' );
    }

    public static function ids( $description, $maximum = 100 ) {
        return self::list_of( array( 'type' => 'integer', 'minimum' => 1 ), $description, $maximum );
    }

    public static function text( $description = '', $maximum = 100000 ) {
        return array( 'type' => 'string', 'maxLength' => $maximum ) + self::described( $description );
    }

    public static function number( $minimum, $maximum, $description = '' ) {
        return array( 'type' => 'number', 'minimum' => $minimum, 'maximum' => $maximum ) + self::described( $description );
    }

    public static function whole_number( $minimum, $maximum, $description = '' ) {
        return array( 'type' => 'integer', 'minimum' => $minimum, 'maximum' => $maximum ) + self::described( $description );
    }

    public static function page() {
        return array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 1 );
    }

    public static function date( $description = '', $can_be_empty = false ) {
        return array(
            'type'        => 'string',
            'pattern'     => $can_be_empty ? '^(\\d{4}-\\d{2}-\\d{2})?$' : '^\\d{4}-\\d{2}-\\d{2}$',
            'description' => trim( $description . ' As YYYY-MM-DD' . ( $can_be_empty ? ', or empty.' : '.' ) ),
        );
    }

    public static function notify_mentioned() {
        return self::flag( 'Sends a message to people whom a text mentions with @ for the first time, after asking first. Without it, nobody hears of the change.' );
    }

    public static function flag( $description = '' ) {
        return array( 'type' => 'boolean' ) + self::described( $description );
    }

    public static function confirm() {
        return self::flag( 'Leave out at first: the answer then says what would happen, and nothing is changed. Set to true once the person has agreed.' );
    }

    public static function choice( $values, $description = '' ) {
        return array( 'type' => 'string', 'enum' => $values ) + self::described( $description );
    }

    public static function list_of( $item, $description = '', $maximum = 100, $minimum = 0 ) {
        return array( 'type' => 'array', 'items' => $item, 'maxItems' => $maximum ) + ( $minimum ? array( 'minItems' => $minimum ) : array() ) + self::described( $description );
    }

    private static function described( $description ) {
        return '' === $description ? array() : array( 'description' => $description );
    }
}
