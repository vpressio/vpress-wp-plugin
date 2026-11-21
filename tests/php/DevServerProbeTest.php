<?php

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/includes/class-vpress.php';

/**
 * Vpress::is_develop_serve(): the admin loads from the Vite dev server only
 * on a development site where Vite itself answers; production never probes.
 */
final class DevServerProbeTest extends TestCase {

	const DEV = array(
		'env'      => 'dev',
		'location' => 'http://localhost:5180',
	);

	protected function setUp(): void {
		$GLOBALS['vpress_test_http_calls'] = array();
		$GLOBALS['vpress_test_http']       = static function () {
			return array(
				'response' => array( 'code' => 200 ),
				'headers'  => array( 'Content-Type' => 'text/javascript' ),
				'body'     => 'import "/node_modules/vite/dist/client/env.mjs";',
			);
		};
	}

	protected function tearDown(): void {
		$GLOBALS['vpress_test_environment'] = 'production';
		$GLOBALS['vpress_test_http']        = null;
	}

	private static function client( $port = '5180' ): array {
		$plugin = ( new ReflectionClass( Vpress::class ) )->newInstanceWithoutConstructor();
		$probe  = new ReflectionMethod( Vpress::class, 'is_develop_serve' );
		return $probe->invoke( $plugin, $port );
	}

	/** The built bundle, under the plugin folder (named after the checkout here). */
	private static function prod(): array {
		return array(
			'env'      => 'prod',
			'location' => 'http://example.test/wp-content/plugins/' . basename( dirname( __DIR__, 2 ) ) . '/admin/dist/',
		);
	}

	public function test_production_site_never_probes(): void {
		$this->assertSame( self::prod(), self::client() );
		$this->assertSame( array(), $GLOBALS['vpress_test_http_calls'] );
	}

	public static function dev_environments(): array {
		return array( array( 'local' ), array( 'development' ) );
	}

	#[DataProvider( 'dev_environments' )]
	public function test_development_site_uses_vite_when_vite_answers( string $environment ): void {
		$GLOBALS['vpress_test_environment'] = $environment;

		$this->assertSame( self::DEV, self::client() );
		$this->assertSame(
			array( array( 'http://localhost:5180/@vite/client', array( 'timeout' => 1, 'redirection' => 0 ) ) ),
			$GLOBALS['vpress_test_http_calls']
		);
	}

	public function test_staging_site_does_not_probe(): void {
		$GLOBALS['vpress_test_environment'] = 'staging';

		$this->assertSame( self::prod(), self::client() );
		$this->assertSame( array(), $GLOBALS['vpress_test_http_calls'] );
	}

	public static function not_vite(): array {
		return array(
			'nothing listening'       => array( new WP_Error( 'http_request_failed', 'cURL error 7: Failed to connect' ) ),
			'another dev server 404'  => array( array( 'response' => array( 'code' => 404 ), 'headers' => array( 'content-type' => 'text/html' ) ) ),
			'html 200 on that port'   => array( array( 'response' => array( 'code' => 200 ), 'headers' => array( 'content-type' => 'text/html; charset=utf-8' ) ) ),
			'200 without a type'      => array( array( 'response' => array( 'code' => 200 ), 'headers' => array() ) ),
			'redirect to a login'     => array( array( 'response' => array( 'code' => 302 ), 'headers' => array( 'content-type' => 'application/javascript' ) ) ),
		);
	}

	#[DataProvider( 'not_vite' )]
	public function test_development_site_falls_back_to_the_bundle_unless_vite_answers( $response ): void {
		$GLOBALS['vpress_test_environment'] = 'local';
		$GLOBALS['vpress_test_http']        = static function () use ( $response ) {
			return $response;
		};

		$this->assertSame( self::prod(), self::client() );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_the_constant_can_turn_the_probe_off_on_a_local_site(): void {
		define( 'VPRESS_DEV_SERVER', false );
		$GLOBALS['vpress_test_environment'] = 'local';

		$this->assertSame( self::prod(), self::client() );
		$this->assertSame( array(), $GLOBALS['vpress_test_http_calls'] );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_the_constant_can_turn_the_probe_on_without_an_environment_type(): void {
		define( 'VPRESS_DEV_SERVER', true );

		$this->assertSame( self::DEV, self::client( 5180 ) );
		$this->assertCount( 1, $GLOBALS['vpress_test_http_calls'] );
	}
}
