<?php
if ( ! defined( 'ABSPATH' ) ) exit;

class SACA_AutoloadAnalyzer {

    private $signatures = [];
    private $active_plugins = [];
    private $active_themes = [];

    // Status Constants
    const STATUS_CORE     = 'CORE_CRITICAL';
    const STATUS_ACTIVE   = 'ACTIVE_PLUGIN';
    const STATUS_THEME    = 'ACTIVE_THEME';
    const STATUS_ORPHAN   = 'ORPHANED';
    const STATUS_TRANSIENT= 'TRANSIENT_CACHE';
    const STATUS_UNKNOWN  = 'UNKNOWN';

    public function __construct( $json_file_path ) {
        $this->load_environment( $json_file_path );
    }

    private function load_environment( $json_file_path ) {
        // 1. Built-in Defaults
        $defaults = [
            'cron' => 'WordPress Core (Cron)', 'siteurl' => 'WordPress Core (Critical)', 'home' => 'WordPress Core (Critical)',
            'blogname' => 'WordPress Core', 'active_plugins' => 'WordPress Core', 'woocommerce_' => 'WooCommerce',
            'wc_' => 'WooCommerce', 'elementor_' => 'Elementor', 'jetpack_' => 'Jetpack', 'jp_' => 'Jetpack',
            'yoast_' => 'Yoast SEO', 'wpseo_' => 'Yoast SEO', 'wordfence_' => 'Wordfence', 'wf_' => 'Wordfence',
            'litespeed' => 'LiteSpeed Cache',
        ];

        // 2. Load JSON
        $json_signatures = [];
        if ( file_exists( $json_file_path ) ) {
            $content = file_get_contents( $json_file_path );
            $decoded = json_decode( $content, true );
            if ( json_last_error() === JSON_ERROR_NONE && is_array( $decoded ) ) {
                $json_signatures = $decoded;
            }
        }

        // 3. Merge & Sort (Longest keys first)
        $this->signatures = array_merge( $defaults, $json_signatures );
        uksort( $this->signatures, function( $a, $b ) { return strlen( $b ) - strlen( $a ); } );

        // 4. Load Active Environment
        if ( function_exists( 'get_option' ) ) {
            $this->active_plugins = get_option( 'active_plugins', [] );
            $theme = wp_get_theme();
            $this->active_themes = [ $theme->get_stylesheet() ];
            if ( $theme->parent() ) $this->active_themes[] = $theme->parent()->get_stylesheet();
        }
    }

    // FIX: Renamed to match the call in the Main PHP file (am_analyze_option)
    public function am_analyze_option( $option_name ) {
        $option_name = trim( sanitize_text_field( $option_name ) );
        $result = [ 'option_name' => $option_name, 'owner' => 'Unknown', 'status' => self::STATUS_UNKNOWN ];

        // Check Signatures
        foreach ( $this->signatures as $prefix => $owner ) {
            if ( stripos( $option_name, $prefix ) === 0 ) {
                $result['owner'] = $owner;
                if ( stripos( $owner, 'Core' ) !== false ) {
                    $result['status'] = self::STATUS_CORE;
                } else {
                    $result['status'] = $this->is_plugin_active( $owner, $prefix ) ? self::STATUS_ACTIVE : self::STATUS_ORPHAN;
                }
                return $result;
            }
        }

        // Check Themes
        foreach ( $this->active_themes as $theme ) {
            if ( $theme && stripos( $option_name, $theme ) !== false ) {
                $result['owner'] = "Active Theme ($theme)"; $result['status'] = self::STATUS_THEME; return $result;
            }
        }

        // Check Transients
        if ( strpos( $option_name, '_transient_' ) === 0 || strpos( $option_name, '_site_transient_' ) === 0 ) {
            $result['owner'] = 'WordPress Core (Transient)'; $result['status'] = self::STATUS_TRANSIENT; return $result;
        }

        return $result;
    }

    private function is_plugin_active( $name, $prefix ) {
        $slug = trim( str_replace( '_', '-', $prefix ), '-' );
        if ( $prefix === 'wc_' ) $slug = 'woocommerce';
        if ( $prefix === 'jp_' ) $slug = 'jetpack';
        if ( empty( $this->active_plugins ) ) return false;
        foreach ( $this->active_plugins as $plugin_path ) {
            if ( stripos( $plugin_path, $slug ) !== false ) return true;
            if ( stripos( $plugin_path, str_replace(' ', '-', strtolower($name)) ) !== false ) return true;
        }
        return false;
    }

    public function run_analysis() {
        global $wpdb;
        $analysis_table = $wpdb->prefix . 'saca_analysis';
        
        // 1. Create Table (Core File Exception: Allowed inside function)
        $charset_collate = $wpdb->get_charset_collate();
        $sql = "CREATE TABLE IF NOT EXISTS $analysis_table (
            option_name VARCHAR(191) NOT NULL,
            detected_owner VARCHAR(100) DEFAULT 'Unknown',
            detected_status VARCHAR(50) DEFAULT 'UNKNOWN',
            last_updated DATETIME DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY  (option_name),
            KEY detected_status (detected_status)
        ) $charset_collate;";
        
        require_once( ABSPATH . 'wp-admin/includes/upgrade.php' );
        dbDelta( $sql );

        // 2. Scan Loop
        $offset = 0;
        $batch_size = 500;

        do {
            // SECURE QUERY: Use prepare for limits
            $options = $wpdb->get_results( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} LIMIT %d OFFSET %d", $batch_size, $offset ) );
            
            if ( empty( $options ) ) break;

            foreach ( $options as $opt ) {
                // FIX: Updated method call to match the renamed function above
                $result = $this->am_analyze_option( $opt->option_name );
                
                $wpdb->query( $wpdb->prepare( 
                    "INSERT INTO $analysis_table (option_name, detected_owner, detected_status, last_updated) 
                     VALUES (%s, %s, %s, NOW())
                     ON DUPLICATE KEY UPDATE detected_owner = VALUES(detected_owner), detected_status = VALUES(detected_status), last_updated = NOW()",
                    $opt->option_name,
                    $result['owner'],
                    $result['status']
                ) );
            }

            $offset += $batch_size;
            if ( $offset > 200000 ) break; // Safety break

        } while ( count( $options ) == $batch_size );

        return true;
    }
}