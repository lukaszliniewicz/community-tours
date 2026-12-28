<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * The texts of the plugin in the language of the website. PHP and the app share one catalogue, so a
 * translation is one .po file, from the languages folder or from a plugin such as Loco Translate.
 */
class Community_Tour_Translation_Service {
    private const DOMAIN = 'community-tour';

    public static function register_hooks() {
        add_action( 'init', array( self::class, 'load' ), 0 );
    }

    public static function load() {
        load_plugin_textdomain( self::DOMAIN, false, dirname( plugin_basename( dirname( __DIR__ ) ) ) . '/languages' );
    }

    /**
     * What the app needs, as @wordpress/i18n reads it.
     *
     * @return array{language: string, translations?: array}
     */
    public static function get_app_data() {
        $locale = determine_locale();
        $catalogue = get_translations_for_domain( self::DOMAIN );
        $texts = array();
        foreach ( $catalogue->entries as $entry ) {
            if ( array_filter( $entry->translations ) ) {
                $texts[ ( $entry->context ? $entry->context . "\4" : '' ) . $entry->singular ] = $entry->translations;
            }
        }
        if ( ! $texts ) {
            // An English interface has English dates, wherever the website is.
            return array( 'language' => str_starts_with( $locale, 'en' ) ? str_replace( '_', '-', $locale ) : 'en-GB' );
        }

        return array(
            'language'     => str_replace( '_', '-', $locale ),
            'translations' => array( '' => array( 'plural_forms' => $catalogue->headers['Plural-Forms'] ?? 'nplurals=2; plural=(n != 1);' ) ) + $texts,
        );
    }
}
