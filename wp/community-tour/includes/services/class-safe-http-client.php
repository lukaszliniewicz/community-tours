<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Bounded, redirect-aware, DNS-pinned HTTP client for standalone installs.
 *
 * The IARF Network helper remains the preferred ecosystem boundary. This
 * local client gives Community Tour the same fail-closed behavior when the
 * Network plugin is not installed.
 */
final class Community_Tour_Safe_HTTP_Client {
    private $resolver;
    private $transport;
    private $metric;

    public function __construct( $resolver = null, $transport = null, $metric = null ) {
        $this->resolver = is_callable( $resolver ) ? $resolver : array( $this, 'resolve_dns' );
        $this->transport = is_callable( $transport ) ? $transport : array( $this, 'curl_transport' );
        $this->metric = is_callable( $metric ) ? $metric : static function( $event ) {
            if ( function_exists( 'iarf_security_audit_event' ) ) {
                iarf_security_audit_event( 'community_tour_safe_http', array(
                    'source'      => 'public_dns',
                    'result'      => $event['result'] ?? 'unknown',
                    'duration_ms' => $event['duration_ms'] ?? 0,
                    'item_count'  => $event['bytes'] ?? 0,
                    'redirects'   => $event['redirects'] ?? 0,
                ) );
            }
        };
    }

    /**
     * Fetch a bounded public resource without caching or interpreting it.
     *
     * @param string $input_url
     * @param array  $options
     * @return array|WP_Error
     */
    public function get_public_resource( $input_url, array $options = array() ) {
        $maximum_bytes = max(
            1,
            min( 64 * 1024 * 1024, (int) ( $options['maximum_bytes'] ?? 8 * 1024 * 1024 ) )
        );
        $maximum_redirects = max( 0, min( 3, (int) ( $options['maximum_redirects'] ?? 3 ) ) );
        $content_types = array();
        foreach ( (array) ( $options['content_types'] ?? array() ) as $content_type ) {
            $content_type = strtolower( trim( (string) $content_type ) );
            if ( preg_match( '~^[a-z0-9!#$&^_.+-]+/(?:\*|[a-z0-9!#$&^_.+-]+)$~', $content_type ) ) {
                $content_types[] = $content_type;
            }
        }
        $content_types = array_values( array_unique( $content_types ) );
        if ( empty( $content_types ) ) {
            return $this->error( 'safe_http_content_type_required', 500 );
        }

        $current = $this->validate_url( $input_url );
        if ( is_wp_error( $current ) ) {
            return $current;
        }

        $started = microtime( true );
        $redirects = 0;
        $transport_duration = 0;

        while ( true ) {
            $response = call_user_func(
                $this->transport,
                $current['url'],
                $current['addresses'],
                array(
                    'connect_timeout_ms' => max( 250, min( 5000, (int) ( $options['connect_timeout_ms'] ?? 2000 ) ) ),
                    'timeout_ms'         => max( 500, min( 30000, (int) ( $options['timeout_ms'] ?? 15000 ) ) ),
                    'maximum_bytes'      => $maximum_bytes,
                    'maximum_headers'    => 32 * 1024,
                    'content_types'      => $content_types,
                )
            );

            if ( is_wp_error( $response ) || ! is_array( $response ) ) {
                $this->emit_metric( 'resource_transport_error', $started, 0, $redirects, $transport_duration );
                return is_wp_error( $response )
                    ? $response
                    : $this->error( 'safe_http_fetch_failed', 502 );
            }

            $transport_duration += max( 0, (int) ( $response['duration_ms'] ?? 0 ) );
            $status = (int) ( $response['status'] ?? 0 );
            $headers = $this->normalize_headers( (array) ( $response['headers'] ?? array() ) );

            if ( in_array( $status, array( 301, 302, 303, 307, 308 ), true ) ) {
                if ( $redirects >= $maximum_redirects || empty( $headers['location'] ) ) {
                    $this->emit_metric( 'resource_redirect_rejected', $started, 0, $redirects, $transport_duration );
                    return $this->error( 'safe_http_redirect_rejected', 502 );
                }

                $redirect_url = $this->resolve_redirect( $current['url'], (string) $headers['location'] );
                if ( is_wp_error( $redirect_url ) ) {
                    return $redirect_url;
                }
                $current = $this->validate_url( $redirect_url );
                if ( is_wp_error( $current ) ) {
                    return $current;
                }
                $redirects++;
                continue;
            }

            if ( $status < 200 || $status >= 300 ) {
                $this->emit_metric( 'resource_bad_status', $started, 0, $redirects, $transport_duration );
                return $this->error( 'safe_http_bad_status', 502 );
            }

            $content_type = strtolower( trim( explode(
                ';',
                (string) ( $headers['content-type'] ?? '' ),
                2
            )[0] ) );
            if ( ! $this->content_type_allowed( $content_type, $content_types ) ) {
                $this->emit_metric( 'resource_type_rejected', $started, 0, $redirects, $transport_duration );
                return $this->error( 'safe_http_content_type_rejected', 415 );
            }

            $declared_length = (string) ( $headers['content-length'] ?? '' );
            if (
                '' !== $declared_length
                && (
                    ! preg_match( '/^\d+$/', $declared_length )
                    || (int) $declared_length > $maximum_bytes
                )
            ) {
                $this->emit_metric( 'resource_size_rejected', $started, 0, $redirects, $transport_duration );
                return $this->error( 'safe_http_response_too_large', 413 );
            }

            $body = (string) ( $response['body'] ?? '' );
            $bytes = strlen( $body );
            if ( 0 === $bytes ) {
                return $this->error( 'safe_http_empty_response', 502 );
            }
            if ( $bytes > $maximum_bytes ) {
                $this->emit_metric( 'resource_size_rejected', $started, $bytes, $redirects, $transport_duration );
                return $this->error( 'safe_http_response_too_large', 413 );
            }

            $this->emit_metric( 'resource_ok', $started, $bytes, $redirects, $transport_duration );
            return array(
                'body'         => $body,
                'bytes'        => $bytes,
                'content_type' => $content_type,
                'url'          => $current['url'],
            );
        }
    }

    private function validate_url( $url ) {
        $url = trim( (string) $url );
        if (
            '' === $url
            || strlen( $url ) > 2048
            || preg_match( '/[\x00-\x20\x7f\\\\]/', $url )
            || preg_match( '/%(?:00|0a|0d)/i', $url )
        ) {
            return $this->error( 'invalid_url', 400 );
        }

        $parts = parse_url( $url );
        if (
            ! is_array( $parts )
            || empty( $parts['scheme'] )
            || empty( $parts['host'] )
            || isset( $parts['user'] )
            || isset( $parts['pass'] )
            || preg_match( '/%(?:2e|2f|5c)/i', $parts['path'] ?? '' )
        ) {
            return $this->error( 'invalid_url', 400 );
        }

        $scheme = strtolower( (string) $parts['scheme'] );
        if ( ! in_array( $scheme, array( 'http', 'https' ), true ) ) {
            return $this->error( 'invalid_url', 400 );
        }

        $host = strtolower( rtrim( (string) $parts['host'], '.' ) );
        if ( function_exists( 'idn_to_ascii' ) && preg_match( '/[^\x20-\x7e]/', $host ) ) {
            $ascii = idn_to_ascii( $host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46 );
            $host = is_string( $ascii ) ? strtolower( $ascii ) : '';
        }
        if (
            '' === $host
            || 'localhost' === $host
            || str_ends_with( $host, '.localhost' )
            || str_contains( $host, '%' )
            || filter_var( trim( $host, '[]' ), FILTER_VALIDATE_IP )
            || preg_match( '/^(?:0x[0-9a-f]+|[0-9]+)(?:\.(?:0x[0-9a-f]+|[0-9]+)){0,3}$/i', $host )
            || ! preg_match( '/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)*[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/', $host )
        ) {
            return $this->error( 'unsafe_url', 400 );
        }

        $port = isset( $parts['port'] ) ? (int) $parts['port'] : ( 'https' === $scheme ? 443 : 80 );
        if ( ( 'https' === $scheme && 443 !== $port ) || ( 'http' === $scheme && 80 !== $port ) ) {
            return $this->error( 'unsafe_url', 400 );
        }

        $path = $this->normalize_path( (string) ( $parts['path'] ?? '/' ) );
        if ( is_wp_error( $path ) ) {
            return $path;
        }
        $query = isset( $parts['query'] ) && '' !== $parts['query'] ? '?' . $parts['query'] : '';
        $canonical = $scheme . '://' . $host . $path . $query;

        $addresses = call_user_func( $this->resolver, $host );
        if ( is_wp_error( $addresses ) ) {
            return $addresses;
        }
        $addresses = array_values( array_unique( array_filter( array_map( 'strval', (array) $addresses ) ) ) );
        if ( empty( $addresses ) ) {
            return $this->error( 'unsafe_url', 400 );
        }
        foreach ( $addresses as $address ) {
            if ( ! $this->is_public_address( $address ) ) {
                return $this->error( 'unsafe_url', 400 );
            }
        }

        return array(
            'url'       => $canonical,
            'addresses' => $addresses,
        );
    }

    /**
     * FILTER_FLAG_NO_PRIV_RANGE and NO_RES_RANGE do not reject every IANA
     * special-purpose range, so the complete deny list is explicit.
     */
    private function is_public_address( $address ) {
        if (
            false === filter_var(
                (string) $address,
                FILTER_VALIDATE_IP,
                FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
            )
        ) {
            return false;
        }

        $blocked = array(
            '0.0.0.0/8',
            '10.0.0.0/8',
            '100.64.0.0/10',
            '127.0.0.0/8',
            '169.254.0.0/16',
            '172.16.0.0/12',
            '192.0.0.0/24',
            '192.0.2.0/24',
            '192.31.196.0/24',
            '192.52.193.0/24',
            '192.88.99.0/24',
            '192.168.0.0/16',
            '192.175.48.0/24',
            '198.18.0.0/15',
            '198.51.100.0/24',
            '203.0.113.0/24',
            '224.0.0.0/4',
            '240.0.0.0/4',
            '::/96',
            '::ffff:0:0/96',
            '64:ff9b::/96',
            '64:ff9b:1::/48',
            '100::/64',
            '2001::/23',
            '2001:db8::/32',
            '2002::/16',
            '3fff::/20',
            '5f00::/16',
            'fc00::/7',
            'fe80::/10',
            'fec0::/10',
            'ff00::/8',
        );
        foreach ( $blocked as $range ) {
            if ( $this->address_in_cidr( (string) $address, $range ) ) {
                return false;
            }
        }
        return true;
    }

    private function address_in_cidr( $address, $range ) {
        list( $network, $bits ) = array_pad( explode( '/', (string) $range, 2 ), 2, '' );
        $packed_address = @inet_pton( (string) $address );
        $packed_network = @inet_pton( $network );
        $bits = (int) $bits;
        if (
            false === $packed_address
            || false === $packed_network
            || strlen( $packed_address ) !== strlen( $packed_network )
            || $bits < 0
            || $bits > strlen( $packed_address ) * 8
        ) {
            return false;
        }

        $whole_bytes = intdiv( $bits, 8 );
        if (
            $whole_bytes > 0
            && substr( $packed_address, 0, $whole_bytes ) !== substr( $packed_network, 0, $whole_bytes )
        ) {
            return false;
        }
        $remaining = $bits % 8;
        if ( 0 === $remaining ) {
            return true;
        }
        $mask = ( 0xff << ( 8 - $remaining ) ) & 0xff;
        return ( ord( $packed_address[ $whole_bytes ] ) & $mask )
            === ( ord( $packed_network[ $whole_bytes ] ) & $mask );
    }

    private function normalize_path( $path ) {
        if ( '' === $path ) {
            return '/';
        }
        if ( ! str_starts_with( $path, '/' ) ) {
            return $this->error( 'invalid_url', 400 );
        }

        $segments = explode( '/', $path );
        $output = array();
        foreach ( $segments as $segment ) {
            if ( '' === $segment || '.' === $segment ) {
                continue;
            }
            if ( '..' === $segment ) {
                array_pop( $output );
                continue;
            }
            $output[] = $segment;
        }
        $normalized = '/' . implode( '/', $output );
        if ( str_ends_with( $path, '/' ) && '/' !== $normalized ) {
            $normalized .= '/';
        }
        return $normalized;
    }

    public function resolve_dns( $host ) {
        if ( ! function_exists( 'dns_get_record' ) ) {
            return array();
        }
        $records = @dns_get_record( (string) $host, DNS_A | DNS_AAAA );
        $addresses = array();
        foreach ( is_array( $records ) ? $records : array() as $record ) {
            $address = (string) ( $record['ip'] ?? $record['ipv6'] ?? '' );
            if ( '' !== $address ) {
                $addresses[] = $address;
            }
        }
        return $addresses;
    }

    /**
     * cURL transport pins the validated DNS answers and never follows a
     * redirect. Each redirect is returned to get_public_resource for a fresh
     * parse and DNS validation.
     */
    public function curl_transport( $url, array $addresses, array $options ) {
        if ( ! function_exists( 'curl_init' ) ) {
            return $this->error( 'safe_http_transport_unavailable', 503 );
        }

        $parts = parse_url( (string) $url );
        $host = (string) ( $parts['host'] ?? '' );
        $port = (int) ( $parts['port'] ?? ( 'https' === ( $parts['scheme'] ?? '' ) ? 443 : 80 ) );
        if ( '' === $host || empty( $addresses ) ) {
            return $this->error( 'unsafe_url', 400 );
        }

        $body = '';
        $headers = array();
        $header_bytes = 0;
        $too_large = false;
        $maximum_bytes = max( 1, (int) ( $options['maximum_bytes'] ?? 262144 ) );
        $maximum_headers = max( 1024, (int) ( $options['maximum_headers'] ?? 32768 ) );
        $accepted_content_types = array_values( array_filter(
            array_map(
                static function( $value ) {
                    return strtolower( trim( (string) $value ) );
                },
                (array) ( $options['content_types'] ?? array() )
            ),
            static function( $value ) {
                return 1 === preg_match( '~^[a-z0-9!#$&^_.+-]+/(?:\*|[a-z0-9!#$&^_.+-]+)$~', $value );
            }
        ) );
        if ( empty( $accepted_content_types ) ) {
            $accepted_content_types = array( '*/*' );
        }

        $handle = curl_init( (string) $url );
        // One entry with every address: libcurl keeps only the last of several entries for a host.
        $pinned = array_map(
            static function( $address ) {
                return str_contains( $address, ':' ) ? '[' . $address . ']' : $address;
            },
            $addresses
        );

        curl_setopt_array( $handle, array(
            CURLOPT_RETURNTRANSFER  => false,
            CURLOPT_FOLLOWLOCATION  => false,
            CURLOPT_MAXREDIRS       => 0,
            CURLOPT_CONNECTTIMEOUT_MS => max( 250, (int) ( $options['connect_timeout_ms'] ?? 2000 ) ),
            CURLOPT_TIMEOUT_MS      => max( 500, (int) ( $options['timeout_ms'] ?? 5000 ) ),
            CURLOPT_SSL_VERIFYPEER  => true,
            CURLOPT_SSL_VERIFYHOST  => 2,
            CURLOPT_PROTOCOLS       => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => 0,
            CURLOPT_RESOLVE         => array( $host . ':' . $port . ':' . implode( ',', $pinned ) ),
            // A proxy would look the host up again and bypass the pinned addresses.
            CURLOPT_PROXY           => '',
            CURLOPT_ENCODING        => '',
            CURLOPT_USERAGENT       => 'Community-Tour/' . COMMUNITY_TOUR_VERSION . '; ' . home_url( '/' ),
            CURLOPT_HTTPHEADER      => array(
                'Accept: ' . implode( ', ', $accepted_content_types ),
                'Connection: close',
            ),
            CURLOPT_HEADERFUNCTION  => static function( $curl, $line ) use ( &$headers, &$header_bytes, $maximum_headers ) {
                $header_bytes += strlen( $line );
                if ( $header_bytes > $maximum_headers ) {
                    return 0;
                }
                $trimmed = trim( $line );
                if ( '' === $trimmed || ! str_contains( $trimmed, ':' ) ) {
                    return strlen( $line );
                }
                list( $name, $value ) = array_map( 'trim', explode( ':', $trimmed, 2 ) );
                $headers[ strtolower( $name ) ] = $value;
                return strlen( $line );
            },
            CURLOPT_WRITEFUNCTION   => static function( $curl, $chunk ) use ( &$body, &$too_large, $maximum_bytes ) {
                if ( strlen( $body ) + strlen( $chunk ) > $maximum_bytes ) {
                    $too_large = true;
                    return 0;
                }
                $body .= $chunk;
                return strlen( $chunk );
            },
        ) );

        $started = microtime( true );
        $ok = curl_exec( $handle );
        $status = (int) curl_getinfo( $handle, CURLINFO_RESPONSE_CODE );
        $duration = (int) round( ( microtime( true ) - $started ) * 1000 );
        $error_number = curl_errno( $handle );

        if ( $too_large ) {
            return $this->error( 'safe_http_response_too_large', 413 );
        }
        if ( false === $ok || 0 !== $error_number ) {
            return $this->error( 'safe_http_fetch_failed', 502 );
        }
        return array(
            'status'      => $status,
            'headers'     => $headers,
            'body'        => $body,
            'duration_ms' => $duration,
        );
    }

    private function resolve_redirect( $base, $location ) {
        $location = trim( (string) $location );
        if ( '' === $location || preg_match( '/[\x00-\x20\x7f\\\\]/', $location ) ) {
            return $this->error( 'invalid_url', 400 );
        }
        if ( preg_match( '#^https?://#i', $location ) ) {
            return $location;
        }

        $base_parts = parse_url( (string) $base );
        if ( ! is_array( $base_parts ) || empty( $base_parts['scheme'] ) || empty( $base_parts['host'] ) ) {
            return $this->error( 'invalid_url', 400 );
        }
        if ( str_starts_with( $location, '//' ) ) {
            return $base_parts['scheme'] . ':' . $location;
        }

        $origin = $base_parts['scheme'] . '://' . $base_parts['host'];
        if ( isset( $base_parts['port'] ) ) {
            $origin .= ':' . (int) $base_parts['port'];
        }
        if ( str_starts_with( $location, '/' ) ) {
            return $origin . $location;
        }
        if ( str_starts_with( $location, '?' ) ) {
            return $origin . ( $base_parts['path'] ?? '/' ) . $location;
        }

        $directory = preg_replace( '#/[^/]*$#', '/', (string) ( $base_parts['path'] ?? '/' ) );
        return $origin . $directory . $location;
    }

    private function normalize_headers( array $headers ) {
        $normalized = array();
        foreach ( $headers as $name => $value ) {
            $normalized[ strtolower( trim( (string) $name ) ) ] = is_array( $value )
                ? end( $value )
                : trim( (string) $value );
        }
        return $normalized;
    }

    private function content_type_allowed( $content_type, array $allowed ) {
        if ( ! is_string( $content_type ) || '' === $content_type ) {
            return false;
        }
        foreach ( $allowed as $candidate ) {
            if ( hash_equals( $candidate, $content_type ) ) {
                return true;
            }
            if (
                str_ends_with( $candidate, '/*' )
                && str_starts_with( $content_type, substr( $candidate, 0, -1 ) )
                && ! str_contains( substr( $content_type, strlen( $candidate ) - 1 ), '/' )
            ) {
                return true;
            }
        }
        return false;
    }

    private function emit_metric( $result, $started, $bytes, $redirects, $transport_duration ) {
        $result = strtolower( preg_replace( '/[^a-z0-9_-]+/i', '_', (string) $result ) );
        call_user_func( $this->metric, array(
            'result'      => trim( $result, '_' ),
            'duration_ms' => max(
                (int) round( ( microtime( true ) - $started ) * 1000 ),
                (int) $transport_duration
            ),
            'bytes'       => max( 0, (int) $bytes ),
            'redirects'   => max( 0, (int) $redirects ),
        ) );
    }

    private function error( $code, $status ) {
        $messages = array(
            'invalid_url'                     => __( 'A valid public URL is required.', 'community-tour' ),
            'unsafe_url'                      => __( 'The requested URL is not publicly reachable.', 'community-tour' ),
            'safe_http_content_type_required' => __( 'A safe media type allowlist is required.', 'community-tour' ),
            'safe_http_transport_unavailable' => __( 'Safe outbound HTTP is unavailable.', 'community-tour' ),
            'safe_http_fetch_failed'          => __( 'The URL could not be fetched safely.', 'community-tour' ),
            'safe_http_redirect_rejected'     => __( 'The URL redirected too many times.', 'community-tour' ),
            'safe_http_bad_status'            => __( 'The URL did not return a usable resource.', 'community-tour' ),
            'safe_http_content_type_rejected' => __( 'The URL returned an unsupported media type.', 'community-tour' ),
            'safe_http_response_too_large'    => __( 'The URL returned too much data.', 'community-tour' ),
            'safe_http_empty_response'        => __( 'The URL returned an empty response.', 'community-tour' ),
        );
        return new WP_Error(
            $code,
            $messages[ $code ] ?? __( 'The URL could not be fetched safely.', 'community-tour' ),
            array( 'status' => (int) $status )
        );
    }
}

/**
 * Prefer the IARF platform boundary when present; otherwise use the local
 * standalone implementation.
 *
 * @param string $url
 * @param array  $options
 * @return array|WP_Error
 */
function community_tour_fetch_safe_public_resource( $url, array $options ) {
    if ( function_exists( 'iarf_fetch_safe_public_resource' ) ) {
        return iarf_fetch_safe_public_resource( $url, $options );
    }

    static $client = null;
    if ( ! $client instanceof Community_Tour_Safe_HTTP_Client ) {
        $client = new Community_Tour_Safe_HTTP_Client();
    }
    return $client->get_public_resource( $url, $options );
}
