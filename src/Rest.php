<?php
/**
 * REST API used by the dashboard and the Media Library buttons: /wp-json/mgio/v1/...
 *
 * @package MGIO
 */

namespace MGIO;

defined( 'ABSPATH' ) || exit;

final class Rest {

	public const NS = 'mgio/v1';

	public static function register(): void {
		register_rest_route(
			self::NS,
			'/status',
			[
				'methods'             => 'GET',
				'callback'            => [ self::class, 'status' ],
				'permission_callback' => [ self::class, 'can_manage' ],
			]
		);
		register_rest_route(
			self::NS,
			'/bulk',
			[
				'methods'             => 'POST',
				'callback'            => [ self::class, 'bulk' ],
				'permission_callback' => [ self::class, 'can_manage' ],
				'args'                => [
					'action' => [ 'type' => 'string', 'enum' => [ 'start', 'stop', 'tick' ], 'required' => true ],
					'scope'  => [ 'type' => 'string', 'enum' => Queue::SCOPES, 'default' => 'missing' ],
				],
			]
		);
		register_rest_route(
			self::NS,
			'/media/(?P<id>\d+)/(?P<act>optimize|reoptimize|restore)',
			[
				'methods'             => 'POST',
				'callback'            => [ self::class, 'media' ],
				'permission_callback' => static fn( $request ) => current_user_can( 'upload_files' ) && current_user_can( 'edit_post', (int) $request['id'] ),
			]
		);
		// Image widths measured while an administrator looks at the site (see Sizes). Not open to visitors.
		register_rest_route(
			self::NS,
			'/sizes',
			[
				'methods'             => 'POST',
				'callback'            => [ self::class, 'sizes' ],
				'permission_callback' => [ Sizes::class, 'can_measure' ],
			]
		);
		register_rest_route(
			self::NS,
			'/tools/(?P<tool>[a-z-]+)',
			[
				'methods'             => 'POST',
				'callback'            => [ self::class, 'tool' ],
				'permission_callback' => [ self::class, 'can_manage' ],
			]
		);
	}

	public static function can_manage(): bool {
		return current_user_can( 'manage_options' );
	}

	public static function payload( bool $fresh = false ): array {
		Queue::heal();
		return [
			'stats'  => Stats::get( $fresh ),
			'found'  => Found::counts(),
			'sizes'  => Sizes::counts(),
			'bulk'   => Queue::state(),
			'server' => Tools::server(),
			'log'    => array_reverse( array_slice( Log::all(), -10 ) ),
			'now'    => time(),
		];
	}

	public static function status( \WP_REST_Request $request ): \WP_REST_Response {
		return rest_ensure_response( self::payload( (bool) $request->get_param( 'fresh' ) ) );
	}

	public static function bulk( \WP_REST_Request $request ): \WP_REST_Response {
		match ( $request['action'] ) {
			'start' => Queue::start( (string) $request['scope'] ),
			'stop'  => Queue::stop(),
			'tick'  => Queue::run_batch( 8.0 ),
		};
		return rest_ensure_response( self::payload() );
	}

	public static function media( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$id     = (int) $request['id'];
		$result = match ( $request['act'] ) {
			'optimize'   => Attachment::process( $id ),
			'reoptimize' => Attachment::process( $id, [ 'force' => true ] ),
			'restore'    => Attachment::restore( $id ),
		};
		Stats::forget();
		if ( is_wp_error( $result ) ) {
			$result->add_data( [ 'status' => 400, 'html' => Admin::cell( $id ) ] );
			return $result;
		}
		return rest_ensure_response(
			[
				'ok'      => true,
				'html'    => Admin::cell( $id ),
				'summary' => Attachment::summary( $id ),
			]
		);
	}

	public static function sizes( \WP_REST_Request $request ): \WP_REST_Response {
		$report = Sizes::parse( $request->get_body() );
		if ( $report && Sizes::record( $report ) > 0 ) {
			// New widths only show once cached pages are rebuilt: clear just the page that measured
			// them. Other pages of the same type pick them up as they expire.
			Integrations::purge_urls( [ Urls::page( $report['p'] ) ] );
		}
		return new \WP_REST_Response( null, 204 );
	}

	public static function tool( \WP_REST_Request $request ): \WP_REST_Response {
		$result = Tools::run( (string) $request['tool'] );
		return rest_ensure_response( $result + [ 'server' => Tools::server() ] );
	}
}
