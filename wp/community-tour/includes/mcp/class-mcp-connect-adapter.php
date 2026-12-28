<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

use WpMcpConnect\Contracts\AuthorizationFailure;
use WpMcpConnect\Contracts\DelegationReferenceV1;
use WpMcpConnect\Contracts\OperationDefinitionV1;
use WpMcpConnect\Contracts\ResourceDefinitionV1;
use WpMcpConnect\Contracts\VerifiedRequestContextV1;
use WpMcpConnect\WordPress\Challenge;
use WpMcpConnect\WordPress\Plugin;

/**
 * Signs people in: with an Application Password, or through the plugin WordPress MCP Connect if the
 * site has it. This is the only file that knows that plugin. Without it, or while it is out of
 * order, Application Passwords work and OAuth sign-ins do not.
 */
class Community_Tour_MCP_Connect_Adapter {
    public const RESOURCE = 'community-tours';
    public const ROUTE = '/community-tour-mcp/v1/mcp';
    private const PROFILE = 'full';
    /** What somebody agrees to on the page where they sign in. */
    private const SCOPES = array(
        'read'          => 'See the tours that you can see: programme, photos, saved places and who takes part',
        'stories.read'  => 'Read the stories in these tours, and your drafts',
        'write'         => 'Change the tours that you can edit, create new ones if you may, and set your saved places and notifications',
        'stories.write' => 'Write, change and delete stories in your name, and announcements for tours that you organise',
        'sharing.write' => 'Change who can see and edit your tours, and make links to share them',
        'admin'         => 'Do what only administrators can do: change the settings and the help page, and delete tours',
    );
    /** A client asks for these at first, and for the others when a tool needs them. */
    private const FIRST_SCOPES = array( 'read', 'stories.read', 'write', 'stories.write' );

    /** The running WordPress MCP Connect while it answers for the current request, and whom it signed in. */
    private static $runtime = null;
    private static $context = null;
    /** Why the current request was refused: status, message, code, and the header that tells a client how to sign in. */
    private static $refusal = null;

    /** An error here would close WordPress MCP Connect for every plugin on the site. */
    public static function register_resource( $catalog ) {
        try {
            self::describe_resource( $catalog );
        } catch ( Throwable $error ) {
            error_log( 'Community Tours MCP, sign-in: ' . $error->getMessage() . ' in ' . $error->getFile() . ':' . $error->getLine() );
        }
    }

    /**
     * Tells WordPress MCP Connect which tools there are and what they need. It asks these functions
     * before it changes the current user, so they go by the number of the person they are given.
     */
    private static function describe_resource( $catalog ) {
        require_once __DIR__ . '/class-mcp-catalog.php';
        $operations = array();
        foreach ( Community_Tour_MCP_Catalog::tools() as $name => $tool ) {
            $more = array_map( array( self::class, 'scope' ), $tool['more_scopes'] ?? array() );
            $operations[] = new OperationDefinitionV1(
                $name,
                array_map( array( self::class, 'scope' ), $tool['scopes'] ),
                $more,
                array( self::PROFILE ),
                static fn( int $user_id ): bool => Community_Tour_MCP_Access::allows( $tool, $user_id ),
                $more ? static fn( int $user_id, array $arguments ): array => array_map( array( self::class, 'scope' ), call_user_func( $tool['scopes_for'], $arguments ) ) : null
            );
        }
        $catalog->register( new ResourceDefinitionV1(
            self::RESOURCE,
            Plugin::instance()->settings()->configuration->siteUrl . '/wp-json' . self::ROUTE,
            self::ROUTE,
            'local',
            array_map( array( self::class, 'scope' ), array_keys( self::SCOPES ) ),
            array_map( array( self::class, 'scope' ), self::FIRST_SCOPES ),
            $operations,
            array( self::class, 'is_member' ),
            static fn( int $user_id, string $scope ): bool => self::is_member( $user_id ) && ( self::scope( 'admin' ) !== $scope || user_can( $user_id, 'manage_options' ) ),
            // By position: versions of WordPress MCP Connect that do not know the names yet then leave them out.
            array_combine( array_map( array( self::class, 'scope' ), array_keys( self::SCOPES ) ), self::SCOPES )
        ) );
    }

    public static function is_member( int $user_id ): bool {
        return $user_id > 0 && get_user_by( 'id', $user_id ) instanceof WP_User;
    }

    private static function scope( $name ) {
        return 'community-tours.' . $name;
    }

    /**
     * Runs something as the person who signed in.
     *
     * @return mixed|WP_Error
     */
    public static function run( $request, callable $operation ) {
        self::$refusal = null;
        $runtime = self::connect();
        $credentials = (string) $request->get_header( 'authorization' );
        $has_password = is_user_logged_in() && rest_get_authenticated_app_password();
        if ( ! $runtime ) {
            if ( '' !== $credentials && ! preg_match( '/^Basic /i', $credentials ) ) {
                return class_exists( Plugin::class )
                    ? self::refuse( 503, 'mcp_sign_in_unavailable', 'Signing in through this website does not work at the moment. Please try again in a few minutes.' )
                    : self::ask_for_password();
            }
            // A cookie is not enough: otherwise a web page could ask through the browser of a signed-in person.
            return $has_password ? $operation() : self::ask_for_password();
        }

        try {
            return $runtime->bridge->run( $request, static function( $context ) use ( $runtime, $operation ) {
                $before = array( self::$runtime, self::$context );
                try {
                    list( self::$runtime, self::$context ) = array( $runtime, $context );
                    return $operation();
                } finally {
                    list( self::$runtime, self::$context ) = $before;
                }
            } );
        } catch ( AuthorizationFailure $failure ) {
            return self::refuse_as( $runtime, $failure );
        }
    }

    /** WordPress MCP Connect, if the site has it and it works. */
    private static function runtime() {
        try {
            return class_exists( Plugin::class ) ? Plugin::instance()?->runtime() : null;
        } catch ( Throwable ) {
            return null;
        }
    }

    /** The same, if it knows this plugin. */
    private static function connect() {
        $runtime = self::runtime();

        return $runtime?->registry->byId( self::RESOURCE ) ? $runtime : null;
    }

    /** Whether apps can sign people in through a page of this website. */
    public static function has_sign_in_page() {
        return null !== self::runtime();
    }

    private static function ask_for_password() {
        return self::refuse( 401, 'mcp_sign_in_required', 'Sign in with a WordPress user name and an Application Password.' );
    }

    /**
     * Checks that the person agreed to what this call does.
     *
     * @return true|WP_Error
     */
    public static function admit( $tool, $arguments ) {
        if ( ! self::$context instanceof VerifiedRequestContextV1 ) {
            return true;
        }
        try {
            self::$runtime->registry->admitOperation( self::$context, $tool, $arguments, self::PROFILE );
            return true;
        } catch ( AuthorizationFailure $failure ) {
            return self::refuse_as( self::$runtime, $failure );
        }
    }

    /** Asks a route of this plugin as the person who signed in. */
    public static function dispatch( $request ) {
        return self::$runtime ? self::$runtime->bridge->dispatchNative( $request ) : rest_do_request( $request );
    }

    /**
     * Identifies the OAuth sign-in, so that something handed out under it can end with it.
     *
     * @return array|null Null for Application Passwords.
     */
    public static function sign_in_reference() {
        if ( ! self::$context instanceof VerifiedRequestContextV1 ) {
            return null;
        }
        $reference = self::$context->delegationReference();

        return array( $reference->credentialId, $reference->expiresAt, $reference->binding );
    }

    /** Whether the sign-in is still in force and still belongs to the same person. */
    public static function is_sign_in_valid( $reference, $user_id ) {
        $runtime = self::connect();
        try {
            return $runtime && $runtime->registry->verifyDelegation( self::RESOURCE, new DelegationReferenceV1( ...$reference ) )->actorId() === (int) $user_id;
        } catch ( Throwable ) {
            return false;
        }
    }

    private static function refuse_as( $runtime, $failure ) {
        $header = null;
        try {
            $header = Challenge::forFailure( $runtime->settings->configuration, $runtime->registry->byId( self::RESOURCE ), $failure );
        } catch ( Throwable $error ) {
            return self::refuse( 503, 'mcp_sign_in_unavailable', 'Signing in through this website does not work at the moment. Please try again in a few minutes.' );
        }
        if ( 'insufficient_scope' === $failure->reason ) {
            return self::refuse( 403, 'insufficient_scope', 'The person has not agreed to this yet. Ask them to connect again and to allow it.', $header, implode( ' ', $failure->requiredScopes ) );
        }

        return 401 === $failure->status
            ? self::refuse( 401, 'mcp_sign_in_required', 'Sign in to use the tours.', $header )
            : self::refuse( $failure->status, 'mcp_refused', 'This account cannot use the tours in this way.', $header );
    }

    private static function refuse( $status, $code, $message, $header = null, $scope = '' ) {
        self::$refusal = array( 'status' => $status, 'header' => $header );

        return new WP_Error( $code, $message, array( 'status' => $status ) + ( $scope ? array( 'required_scope' => $scope ) : array() ) );
    }

    /**
     * A client learns how to sign in, or what else to ask for, from the status and a header. The MCP
     * library has turned a refusal inside a tool into an ordinary answer by now.
     */
    public static function finish( $response, $server, $request ) {
        if ( self::ROUTE !== $request->get_route() ) {
            return $response;
        }
        $response->header( 'Cache-Control', 'private, no-store' );
        $response->header( 'Vary', 'Authorization, Origin' );
        if ( self::$refusal ) {
            $response->set_status( self::$refusal['status'] );
            if ( self::$refusal['header'] ) {
                $response->header( 'WWW-Authenticate', self::$refusal['header'] );
            }
        }

        return $response;
    }
}
