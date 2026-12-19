<?php
/**
 * Tests for checking the hub's tokens.
 *
 * @package useraccesshub
 */

namespace UserAccessHub\Tests;

use UserAccessHub\Base64url;
use UserAccessHub\Invalid_Token;
use UserAccessHub\Key_Set;
use UserAccessHub\Origins;
use UserAccessHub\Token_Verifier;

/**
 * Token_Verifier.
 */
class Test_Token_Verifier extends TestCase {

	const AUDIENCE = 'http://example.org';

	/**
	 * The hub.
	 *
	 * @var Fake_Hub
	 */
	private $hub;

	/**
	 * The verifier under test.
	 *
	 * @var Token_Verifier
	 */
	private $verifier;

	/**
	 * Connects the site to a fake hub.
	 */
	public function set_up() {
		parent::set_up();
		$this->hub = ( new Fake_Hub() )->listen();
		Fake_Hub::connect();
		$connection     = Fake_Hub::connection();
		$this->verifier = new Token_Verifier( $connection, new Key_Set( $connection ), new Origins() );
	}

	/**
	 * A good token gives its claims, records its address, and works once.
	 */
	public function test_good_token_works_once() {
		$token  = $this->hub->sign( Fake_Hub::claims( self::AUDIENCE, array( 'nonce' => 'n-1' ) ), 'uah-sso+jwt' );
		$claims = $this->verifier->verify( $token, 'uah-sso+jwt', self::AUDIENCE, array( 'nonce' => 'n-1' ) );
		$this->assertSame( Fake_Hub::SITE, $claims['site'] );
		$this->assertTrue( ( new Origins() )->is_registered( self::AUDIENCE ) );

		$this->assertRefused( 'replayed', $token );
	}

	/**
	 * Each check refuses what it should.
	 */
	public function test_refusals() {
		$sso = 'uah-sso+jwt';
		$this->assertRefused( 'wrong_type', $this->hub->sign( Fake_Hub::claims( self::AUDIENCE ), 'uah-notify+jwt' ) );
		$this->assertRefused( 'wrong_algorithm', $this->hub->sign( Fake_Hub::claims( self::AUDIENCE ), $sso, array( 'alg' => 'none' ) ) );
		$this->assertRefused( 'wrong_algorithm', $this->hub->sign( Fake_Hub::claims( self::AUDIENCE ), $sso, array( 'alg' => 'HS256' ) ) );
		$this->assertRefused( 'malformed', $this->hub->sign( Fake_Hub::claims( self::AUDIENCE ), $sso, array( 'kid' => '' ) ) );
		$this->assertRefused( 'wrong_site', $this->hub->sign( Fake_Hub::claims( self::AUDIENCE, array( 'site' => 'uahs_01jotherfakesite0000000000' ) ), $sso ) );
		$this->assertRefused( 'wrong_issuer', $this->hub->sign( Fake_Hub::claims( self::AUDIENCE, array( 'iss' => 'https://evil.test' ) ), $sso ) );
		$this->assertRefused( 'wrong_audience', $this->hub->sign( Fake_Hub::claims( 'https://other.example' ), $sso ) );
		$this->assertRefused( 'malformed', $this->hub->sign( Fake_Hub::claims( self::AUDIENCE, array( 'exp' => '9999999999' ) ), $sso ) );
		$this->assertRefused(
			'expired',
			$this->hub->sign(
				Fake_Hub::claims(
					self::AUDIENCE,
					array(
						'iat' => self::NOW - 120,
						'exp' => self::NOW - 31,
					)
				),
				$sso
			)
		);
		$this->assertRefused(
			'not_yet_valid',
			$this->hub->sign(
				Fake_Hub::claims(
					self::AUDIENCE,
					array(
						'iat' => self::NOW + 31,
						'exp' => self::NOW + 90,
					)
				),
				$sso
			)
		);
		$this->assertRefused( 'not_yet_valid', $this->hub->sign( Fake_Hub::claims( self::AUDIENCE, array( 'exp' => self::NOW + 301 ) ), $sso ) );
		$this->assertRefused( 'malformed', $this->hub->sign( Fake_Hub::claims( self::AUDIENCE, array( 'jti' => '' ) ), $sso ) );
		$this->assertRefused( 'claim_mismatch', $this->hub->sign( Fake_Hub::claims( self::AUDIENCE, array( 'nonce' => 'other' ) ), $sso ), array( 'nonce' => 'n-1' ) );
		$this->assertRefused( 'malformed', 'not.a.jwt' );
		$this->assertRefused( 'malformed', 'two.parts' );

		// Within the 30 seconds' leeway.
		$token = $this->hub->sign(
			Fake_Hub::claims(
				self::AUDIENCE,
				array(
					'iat' => self::NOW - 80,
					'exp' => self::NOW - 20,
				)
			),
			$sso
		);
		$this->assertIsArray( $this->verifier->verify( $token, $sso, self::AUDIENCE ) );
	}

	/**
	 * A forged token, signed with another key, fails the signature check
	 * when it borrows the hub's kid, and the key lookup otherwise.
	 */
	public function test_forgeries() {
		$forger = new Fake_Hub();
		$this->assertRefused( 'bad_signature', $forger->sign( Fake_Hub::claims( self::AUDIENCE ), 'uah-sso+jwt', array( 'kid' => $this->hub->kid ) ) );
		$this->assertRefused( 'unknown_key', $forger->sign( Fake_Hub::claims( self::AUDIENCE ), 'uah-sso+jwt' ) );

		// A changed claim breaks the signature.
		$parts           = explode( '.', $this->hub->sign( Fake_Hub::claims( self::AUDIENCE ), 'uah-sso+jwt' ) );
		$claims          = json_decode( Base64url::decode( $parts[1] ), true );
		$claims['roles'] = array( 'administrator' );
		$parts[1]        = Base64url::encode( (string) wp_json_encode( $claims ) );
		$this->assertRefused( 'bad_signature', implode( '.', $parts ) );
	}

	/**
	 * A site with no site ID refuses everything.
	 */
	public function test_not_connected() {
		delete_option( 'useraccesshub_site_id' );
		$this->assertRefused( 'not_connected', $this->hub->sign( Fake_Hub::claims( self::AUDIENCE ), 'uah-sso+jwt' ) );
		$this->assertSame( array(), $this->hub->requests );
	}

	/**
	 * A signed request must be for this method, target and body.
	 */
	public function test_signed_requests() {
		$body   = '{"nonce":"abc"}';
		$target = '/?rest_route=/useraccesshub/v1/verify';
		$sign   = function ( array $claims ) use ( $body, $target ) {
			$claims = array_merge(
				array(
					'htm' => 'POST',
					'htu' => $target,
					'bh'  => Base64url::encode( hash( 'sha256', $body, true ) ),
				),
				$claims
			);
			return 'Bearer ' . $this->hub->sign( Fake_Hub::claims( self::AUDIENCE, $claims ), 'uah-verify+jwt' );
		};

		$claims = $this->verifier->verify_request( $sign( array() ), 'POST', $target, $body, 'uah-verify+jwt' );
		$this->assertSame( $target, $claims['htu'] );

		$wrong = array(
			array( $sign( array( 'htm' => 'GET' ) ), $target, $body ),
			array( $sign( array() ), '/?rest_route=/useraccesshub/v1/roles', $body ),
			array( $sign( array() ), $target, '{"nonce":"abd"}' ),
			array( $sign( array( 'bh' => null ) ), $target, $body ),
		);
		foreach ( $wrong as $case ) {
			try {
				$this->verifier->verify_request( $case[0], 'POST', $case[1], $case[2], 'uah-verify+jwt' );
				$this->fail( 'A request for something else was accepted.' );
			} catch ( Invalid_Token $e ) {
				$this->assertSame( 'wrong_request', $e->reason );
			}
		}

		try {
			$this->verifier->verify_request( 'Basic abc', 'POST', $target, $body, 'uah-verify+jwt' );
			$this->fail( 'A request without a bearer token was accepted.' );
		} catch ( Invalid_Token $e ) {
			$this->assertSame( 'malformed', $e->reason );
		}
	}

	/**
	 * Asserts a token is refused, and why.
	 *
	 * @param string                $reason The reason expected.
	 * @param string                $token  The token.
	 * @param array<string, string> $expect Claims it must have.
	 * @return void
	 */
	private function assertRefused( $reason, $token, array $expect = array() ) {
		try {
			$this->verifier->verify( $token, 'uah-sso+jwt', self::AUDIENCE, $expect );
		} catch ( Invalid_Token $e ) {
			$this->assertSame( $reason, $e->reason, $e->getMessage() );
			return;
		}
		$this->fail( "A token that should be refused ($reason) was accepted." );
	}
}
