<?php
/**
 * WordPress' translation functions for tests that run without WordPress: the English stays.
 */

if ( ! function_exists( '__' ) ) {
    function __( $text, $domain = '' ) {
        return $text;
    }
}
if ( ! function_exists( '_x' ) ) {
    function _x( $text, $context, $domain = '' ) {
        return $text;
    }
}
if ( ! function_exists( '_n' ) ) {
    function _n( $single, $plural, $number, $domain = '' ) {
        return 1 === (int) $number ? $single : $plural;
    }
}
if ( ! function_exists( 'number_format_i18n' ) ) {
    function number_format_i18n( $number, $decimals = 0 ) {
        return number_format( (float) $number, $decimals );
    }
}
