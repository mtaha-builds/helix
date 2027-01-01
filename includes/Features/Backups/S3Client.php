<?php
/**
 * Minimal S3-compatible client (AWS Signature Version 4, pure PHP).
 *
 * @package Helix
 */

namespace Helix\Features\Backups;

defined( 'ABSPATH' ) || exit;

/**
 * Works with AWS S3, Backblaze B2, Wasabi, Cloudflare R2, DigitalOcean Spaces and MinIO.
 * Requests go only to the endpoint the owner entered. Credentials are never logged.
 */
class S3Client {

	/**
	 * Multipart part size (bytes). 8 MB keeps one part inside a 20 s job pass on slow uplinks.
	 */
	const PART_SIZE = 8388608;

	/**
	 * Config.
	 *
	 * @var array
	 */
	private $c;

	/**
	 * Constructor.
	 *
	 * @param array $config endpoint, region, bucket, access_key, secret_key, path_style.
	 */
	public function __construct( array $config ) {
		$endpoint = trim( (string) ( isset( $config['endpoint'] ) ? $config['endpoint'] : '' ) );
		if ( '' === $endpoint ) {
			$endpoint = 's3.amazonaws.com';
		}
		if ( ! preg_match( '#^https?://#i', $endpoint ) ) {
			$endpoint = 'https://' . $endpoint;
		}
		$parts   = parse_url( $endpoint ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url
		$this->c = array(
			'scheme'     => isset( $parts['scheme'] ) ? strtolower( $parts['scheme'] ) : 'https',
			'host'       => isset( $parts['host'] ) ? strtolower( $parts['host'] ) : '',
			'port'       => isset( $parts['port'] ) ? (int) $parts['port'] : 0,
			'region'     => '' !== (string) ( isset( $config['region'] ) ? $config['region'] : '' ) ? (string) $config['region'] : 'us-east-1',
			'bucket'     => (string) ( isset( $config['bucket'] ) ? $config['bucket'] : '' ),
			'key'        => (string) ( isset( $config['access_key'] ) ? $config['access_key'] : '' ),
			'secret'     => (string) ( isset( $config['secret_key'] ) ? $config['secret_key'] : '' ),
			'path_style' => ! empty( $config['path_style'] ),
		);
	}

	/**
	 * RFC 3986 encoding (S3 flavour).
	 *
	 * @param string $s      String.
	 * @param bool   $slash  Keep '/'.
	 * @return string
	 */
	public static function encode( $s, $slash = false ) {
		$out = rawurlencode( (string) $s );
		$out = str_replace( '%7E', '~', $out );
		return $slash ? str_replace( '%2F', '/', $out ) : $out;
	}

	/**
	 * Host and canonical path for an object key.
	 *
	 * @param string $key Object key ('' for the bucket).
	 * @return array [ host, path ]
	 */
	public function locate( $key ) {
		$host = $this->c['host'] . ( $this->c['port'] ? ':' . $this->c['port'] : '' );
		$key  = ltrim( (string) $key, '/' );
		if ( $this->c['path_style'] ) {
			return array( $host, '/' . self::encode( $this->c['bucket'] ) . '/' . self::encode( $key, true ) );
		}
		return array( self::encode( $this->c['bucket'] ) . '.' . $host, '/' . self::encode( $key, true ) );
	}

	/**
	 * Canonical query string.
	 *
	 * @param array $query Query.
	 * @return string
	 */
	public static function canonical_query( array $query ) {
		$pairs = array();
		foreach ( $query as $k => $v ) {
			$pairs[ self::encode( $k ) ] = self::encode( (string) $v );
		}
		ksort( $pairs, SORT_STRING );
		$out = array();
		foreach ( $pairs as $k => $v ) {
			$out[] = $k . '=' . $v;
		}
		return implode( '&', $out );
	}

	/**
	 * Sign a request (SigV4). Pure function, unit tested against the AWS example.
	 *
	 * @param string $method       Method.
	 * @param string $host         Host header value.
	 * @param string $path         Canonical (already encoded) path.
	 * @param array  $query        Query.
	 * @param array  $headers      Extra headers (lowercase names) to sign.
	 * @param string $payload_hash Hex sha256 of the body (or UNSIGNED-PAYLOAD).
	 * @param int    $time         Unix time.
	 * @param string $region       Region.
	 * @param string $access       Access key.
	 * @param string $secret       Secret key.
	 * @param string $service      Service.
	 * @return array Headers to send (incl. Authorization).
	 */
	public static function sign( $method, $host, $path, array $query, array $headers, $payload_hash, $time, $region, $access, $secret, $service = 's3' ) {
		$amz_date = gmdate( 'Ymd\THis\Z', $time );
		$date     = gmdate( 'Ymd', $time );
		$all      = array_change_key_case( $headers, CASE_LOWER );
		$all['host']                 = $host;
		$all['x-amz-date']           = $amz_date;
		$all['x-amz-content-sha256'] = $payload_hash;
		ksort( $all, SORT_STRING );
		$canonical_headers = '';
		foreach ( $all as $k => $v ) {
			$canonical_headers .= $k . ':' . trim( preg_replace( '/\s+/', ' ', (string) $v ) ) . "\n";
		}
		$signed    = implode( ';', array_keys( $all ) );
		$canonical = strtoupper( $method ) . "\n" . $path . "\n" . self::canonical_query( $query ) . "\n" . $canonical_headers . "\n" . $signed . "\n" . $payload_hash;
		$scope     = $date . '/' . $region . '/' . $service . '/aws4_request';
		$to_sign   = "AWS4-HMAC-SHA256\n" . $amz_date . "\n" . $scope . "\n" . hash( 'sha256', $canonical );
		$k_date    = hash_hmac( 'sha256', $date, 'AWS4' . $secret, true );
		$k_region  = hash_hmac( 'sha256', $region, $k_date, true );
		$k_service = hash_hmac( 'sha256', $service, $k_region, true );
		$k_signing = hash_hmac( 'sha256', 'aws4_request', $k_service, true );
		$signature = hash_hmac( 'sha256', $to_sign, $k_signing );
		unset( $all['host'] ); // WordPress HTTP sets Host itself.
		$all['authorization'] = 'AWS4-HMAC-SHA256 Credential=' . $access . '/' . $scope . ', SignedHeaders=' . $signed . ', Signature=' . $signature;
		return $all;
	}

	/**
	 * Perform a request.
	 *
	 * @param string $method  Method.
	 * @param string $key     Object key.
	 * @param array  $query   Query.
	 * @param string $body    Body.
	 * @param array  $headers Extra headers.
	 * @param array  $http    Extra wp_remote_request args (timeout, stream, filename).
	 * @return array { ok, code, headers, body, error }
	 */
	public function request( $method, $key = '', array $query = array(), $body = '', array $headers = array(), array $http = array() ) {
		if ( '' === $this->c['host'] || '' === $this->c['bucket'] || '' === $this->c['key'] || '' === $this->c['secret'] ) {
			return array(
				'ok' => false,
				'code' => 0,
				'headers' => array(),
				'body' => '',
				'error' => __( 'The destination is missing its endpoint, bucket or keys.', 'helix' ),
			);
		}
		list( $host, $path ) = $this->locate( $key );
		$hash   = hash( 'sha256', (string) $body );
		$signed = self::sign( $method, $host, $path, $query, $headers, $hash, time(), $this->c['region'], $this->c['key'], $this->c['secret'] );
		$qs     = self::canonical_query( $query );
		$url    = $this->c['scheme'] . '://' . $host . $path . ( '' !== $qs ? '?' . $qs : '' );
		$args   = array_merge(
			array(
				'method'             => strtoupper( $method ),
				'headers'            => $signed,
				'body'               => '' === (string) $body ? null : $body,
				'timeout'            => 60,
				'redirection'        => 0,
				'reject_unsafe_urls' => false, // Owner-entered endpoint, may be a LAN MinIO.
				'user-agent'         => 'Helix-Backups/1.0',
			),
			$http
		);
		$res    = wp_remote_request( $url, $args );
		if ( is_wp_error( $res ) ) {
			return array(
				'ok' => false,
				'code' => 0,
				'headers' => array(),
				'body' => '',
				'error' => $res->get_error_message(),
			);
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		$hdrs = wp_remote_retrieve_headers( $res );
		$hdrs = is_object( $hdrs ) && method_exists( $hdrs, 'getAll' ) ? $hdrs->getAll() : (array) $hdrs;
		$text = (string) wp_remote_retrieve_body( $res );
		$ok   = $code >= 200 && $code < 300;
		return array(
			'ok'      => $ok,
			'code'    => $code,
			'headers' => array_change_key_case( $hdrs, CASE_LOWER ),
			'body'    => $text,
			'error'   => $ok ? '' : self::error_text( $code, $text ),
		);
	}

	/**
	 * Readable error from an S3 XML error body.
	 *
	 * @param int    $code HTTP code.
	 * @param string $body Body.
	 * @return string
	 */
	public static function error_text( $code, $body ) {
		$msg = '';
		if ( preg_match( '#<Code>([^<]+)</Code>#', (string) $body, $m ) ) {
			$msg = $m[1];
			if ( preg_match( '#<Message>([^<]+)</Message>#', (string) $body, $m2 ) ) {
				$msg .= ': ' . $m2[1];
			}
		}
		if ( '' === $msg ) {
			$msg = 403 === (int) $code ? __( 'Access denied. Check the keys and that they may write to this bucket.', 'helix' ) : ( 404 === (int) $code ? __( 'Bucket or object not found. Check the bucket name, region and endpoint.', 'helix' ) : sprintf( /* translators: %d: HTTP status */ __( 'The storage answered HTTP %d.', 'helix' ), (int) $code ) );
		}
		return substr( wp_strip_all_tags( $msg ), 0, 250 );
	}

	/**
	 * Upload a small object in one request.
	 *
	 * @param string $key  Key.
	 * @param string $body Body.
	 * @return array
	 */
	public function put( $key, $body ) {
		return $this->request( 'PUT', $key, array(), $body, array( 'content-type' => 'application/octet-stream' ), array( 'timeout' => 120 ) );
	}

	/**
	 * HEAD an object.
	 *
	 * @param string $key Key.
	 * @return array
	 */
	public function head( $key ) {
		return $this->request( 'HEAD', $key, array(), '', array(), array( 'timeout' => 20 ) );
	}

	/**
	 * Delete an object.
	 *
	 * @param string $key Key.
	 * @return array
	 */
	public function delete( $key ) {
		return $this->request( 'DELETE', $key, array(), '', array(), array( 'timeout' => 20 ) );
	}

	/**
	 * Start a multipart upload.
	 *
	 * @param string $key Key.
	 * @return string|\WP_Error Upload id.
	 */
	public function multipart_start( $key ) {
		$r = $this->request( 'POST', $key, array( 'uploads' => '' ), '', array( 'content-type' => 'application/octet-stream' ), array( 'timeout' => 30 ) );
		if ( ! $r['ok'] || ! preg_match( '#<UploadId>([^<]+)</UploadId>#', $r['body'], $m ) ) {
			return new \WP_Error( 'helix_s3_multipart', $r['error'] ? $r['error'] : __( 'The storage did not start the upload.', 'helix' ) );
		}
		return html_entity_decode( $m[1], ENT_QUOTES | ENT_XML1 );
	}

	/**
	 * Upload one part.
	 *
	 * @param string $key       Key.
	 * @param string $upload_id Upload id.
	 * @param int    $number    Part number (1-based).
	 * @param string $body      Bytes.
	 * @return string|\WP_Error ETag.
	 */
	public function multipart_part( $key, $upload_id, $number, $body ) {
		$r = $this->request(
			'PUT',
			$key,
			array(
				'partNumber' => (string) (int) $number,
				'uploadId'   => $upload_id,
			),
			$body,
			array(),
			array( 'timeout' => 120 )
		);
		if ( ! $r['ok'] || empty( $r['headers']['etag'] ) ) {
			return new \WP_Error( 'helix_s3_part', $r['error'] ? $r['error'] : __( 'A part of the upload was not accepted.', 'helix' ) );
		}
		$etag = $r['headers']['etag'];
		return is_array( $etag ) ? (string) reset( $etag ) : (string) $etag;
	}

	/**
	 * Complete a multipart upload.
	 *
	 * @param string $key       Key.
	 * @param string $upload_id Upload id.
	 * @param array  $etags     number => etag.
	 * @return true|\WP_Error
	 */
	public function multipart_complete( $key, $upload_id, array $etags ) {
		ksort( $etags, SORT_NUMERIC );
		$xml = '<CompleteMultipartUpload>';
		foreach ( $etags as $n => $etag ) {
			$xml .= '<Part><PartNumber>' . (int) $n . '</PartNumber><ETag>' . htmlspecialchars( (string) $etag, ENT_XML1 ) . '</ETag></Part>';
		}
		$xml .= '</CompleteMultipartUpload>';
		$r    = $this->request( 'POST', $key, array( 'uploadId' => $upload_id ), $xml, array( 'content-type' => 'application/xml' ), array( 'timeout' => 120 ) );
		// S3 can answer 200 with an <Error> body.
		if ( ! $r['ok'] || false !== strpos( $r['body'], '<Error>' ) ) {
			return new \WP_Error( 'helix_s3_complete', $r['error'] ? $r['error'] : self::error_text( 500, $r['body'] ) );
		}
		return true;
	}

	/**
	 * Abort a multipart upload (best effort).
	 *
	 * @param string $key       Key.
	 * @param string $upload_id Upload id.
	 * @return void
	 */
	public function multipart_abort( $key, $upload_id ) {
		$this->request( 'DELETE', $key, array( 'uploadId' => $upload_id ), '', array(), array( 'timeout' => 20 ) );
	}

	/**
	 * Download a byte range and append it to a local file.
	 *
	 * @param string $key   Key.
	 * @param int    $from  First byte.
	 * @param int    $to    Last byte (inclusive).
	 * @param string $local Local path.
	 * @return int|\WP_Error Bytes written.
	 */
	public function get_range( $key, $from, $to, $local ) {
		$r = $this->request( 'GET', $key, array(), '', array( 'range' => 'bytes=' . (int) $from . '-' . (int) $to ), array( 'timeout' => 120 ) );
		if ( ! $r['ok'] ) {
			return new \WP_Error( 'helix_s3_get', $r['error'] );
		}
		$written = file_put_contents( $local, $r['body'], FILE_APPEND ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		return false === $written ? new \WP_Error( 'helix_s3_write', __( 'Could not write the downloaded part to disk.', 'helix' ) ) : (int) $written;
	}

	/**
	 * List keys under a prefix (ListObjectsV2), up to $max.
	 *
	 * @param string $prefix Prefix.
	 * @param int    $max    Max keys.
	 * @return array|\WP_Error [ [ key, size ] ]
	 */
	public function list_keys( $prefix, $max = 2000 ) {
		$out   = array();
		$token = '';
		do {
			$q = array(
				'list-type' => '2',
				'prefix'    => ltrim( (string) $prefix, '/' ),
				'max-keys'  => '1000',
			);
			if ( '' !== $token ) {
				$q['continuation-token'] = $token;
			}
			$r = $this->request( 'GET', '', $q, '', array(), array( 'timeout' => 30 ) );
			if ( ! $r['ok'] ) {
				return new \WP_Error( 'helix_s3_list', $r['error'] );
			}
			if ( preg_match_all( '#<Contents>.*?<Key>([^<]+)</Key>.*?<Size>(\d+)</Size>.*?</Contents>#s', $r['body'], $m, PREG_SET_ORDER ) ) {
				foreach ( $m as $row ) {
					$out[] = array( html_entity_decode( $row[1], ENT_QUOTES | ENT_XML1 ), (int) $row[2] );
				}
			}
			$token = preg_match( '#<NextContinuationToken>([^<]+)</NextContinuationToken>#', $r['body'], $t ) ? html_entity_decode( $t[1], ENT_QUOTES | ENT_XML1 ) : '';
		} while ( '' !== $token && count( $out ) < $max );
		return $out;
	}

	/**
	 * Expected ETag of a multipart object (md5 of the part md5s + "-N").
	 *
	 * @param string[] $part_md5_hex Part md5s (hex) in order.
	 * @return string
	 */
	public static function multipart_etag( array $part_md5_hex ) {
		$bin = '';
		foreach ( $part_md5_hex as $hex ) {
			$bin .= pack( 'H*', $hex );
		}
		return md5( $bin ) . '-' . count( $part_md5_hex );
	}
}
