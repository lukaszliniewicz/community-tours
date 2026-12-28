<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once __DIR__ . '/class-mcp-catalog.php';

use Mcp\Schema\Content\ImageContent;
use Mcp\Schema\Content\TextContent;
use Mcp\Schema\ResourceDefinition;
use Mcp\Schema\Result\CallToolResult;
use Mcp\Schema\ServerCapabilities;
use Mcp\Schema\Tool;
use Mcp\Schema\ToolAnnotations;
use Mcp\Server\ClientGateway;
use Mcp\Server\Handler\ResourceHandlerInterface;
use Mcp\Server\Handler\ToolHandlerInterface;
use Mcp\Server\Server;
use Mcp\Server\Wire\CachePolicy;

/**
 * Describes the catalogue to the MCP library. Without a session store the library serves both
 * the current protocol and the older ones, and nothing has to be kept between requests.
 */
class Community_Tour_MCP_Server_Factory {
    public static function create(): Server {
        $builder = Server::builder()
            ->setServerInfo( 'community-tours', COMMUNITY_TOUR_VERSION, title: 'Community Tours' )
            ->setInstructions( Community_Tour_MCP_Catalog::INSTRUCTIONS )
            ->setCapabilities( new ServerCapabilities( prompts: false ) )
            ->setCachePolicy( CachePolicy::none() )
            ->withoutInputRequiredShim();

        foreach ( Community_Tour_MCP_Catalog::tools_for_current_user() as $name => $tool ) {
            $builder->add(
                new Tool( $name, $tool['title'], $tool['input'], $tool['description'], ToolAnnotations::fromArray( $tool['annotations'] ) ),
                new class( $name ) implements ToolHandlerInterface {
                    public function __construct( private string $name ) {}

                    public function execute( array $arguments, ClientGateway $gateway ): CallToolResult {
                        $result = Community_Tour_MCP_Catalog::call( $this->name, $arguments );
                        $pictures = array_map(
                            static fn( $path ) => new ImageContent( base64_encode( (string) file_get_contents( $path ) ), wp_get_image_mime( $path ) ),
                            $result['data']['pictures'] ?? array()
                        );
                        unset( $result['data']['pictures'] );
                        // Clients of the older protocols read the text, newer ones the structure.
                        return new CallToolResult( array( new TextContent( wp_json_encode( $result, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) ), ...$pictures ), ! $result['ok'], $result );
                    }
                }
            );
        }

        $builder->add(
            new ResourceDefinition( Community_Tour_MCP_Catalog::GUIDE, 'guide', 'Guide to Community Tours', 'What tours contain, how to change them, and what to be careful with.', 'text/markdown' ),
            new class() implements ResourceHandlerInterface {
                public function read( string $uri, ClientGateway $gateway ): string {
                    return (string) file_get_contents( __DIR__ . '/guide.md' );
                }
            }
        );

        return $builder->build();
    }
}
