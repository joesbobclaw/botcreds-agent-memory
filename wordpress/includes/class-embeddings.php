<?php
/**
 * OpenAI embeddings and cosine similarity for BotCreds Agent Memory.
 *
 * Only active when the `botcreds_memory_openai_key` option is set.
 *
 * @package BotCreds_Agent_Memory
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Handles embedding generation via OpenAI and vector similarity search.
 */
class Botcreds_Memory_Embeddings {

	/**
	 * Default OpenAI embedding model.
	 */
	const MODEL = 'text-embedding-3-small';

	/**
	 * Embedding dimensions for the default model.
	 */
	const DIMS = 1536;

	private static $last_error = array();

	public static function last_error(): array {
		return self::$last_error;
	}

	/**
	 * Check if vector mode is enabled (OpenAI key is configured).
	 *
	 * @return bool
	 */
	public static function is_enabled(): bool {
		$key = get_option( 'botcreds_memory_openai_key', '' );
		return ! empty( $key );
	}

	/**
	 * Generate an embedding for the given text via the OpenAI API.
	 *
	 * @param string $text The text to embed.
	 * @return array|null Float array of the embedding, or null on error.
	 */
	public static function embed( string $text ): ?array {
		self::$last_error = array();
		$api_key = get_option( 'botcreds_memory_openai_key', '' );

		if ( empty( $api_key ) ) {
			self::$last_error = array( 'message' => 'Embedding API key is not configured.', 'retryable' => false, 'code' => 401 );
			return null;
		}

		$model = get_option( 'botcreds_memory_embedding_model', self::MODEL );

		$response = wp_remote_post(
			'https://api.openai.com/v1/embeddings',
			array(
				'timeout'     => 10,
				'redirection' => 0,
				'headers' => array(
					'Authorization' => 'Bearer ' . $api_key,
					'Content-Type'  => 'application/json',
				),
				'body'    => wp_json_encode( array(
					'model' => $model,
					'input' => $text,
				) ),
			)
		);

		if ( is_wp_error( $response ) ) {
			self::$last_error = array( 'message' => 'Embedding network request failed; retry pending.', 'retryable' => true, 'code' => 0 );
			return null;
		}

		$code = wp_remote_retrieve_response_code( $response );
		$body = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( $code !== 200 ) {
			// Provider bodies may echo entry content or credentials: never persist them.
			self::$last_error = array( 'message' => 'Embedding API returned HTTP ' . (int) $code . '.',
				'retryable' => $code === 429 || $code >= 500 || $code === 408,
				'code' => (int) $code );
			return null;
		}
		$vector = $body['data'][0]['embedding'] ?? null;
		if ( ! is_array( $vector ) || ! $vector || array_keys( $vector ) !== range( 0, count( $vector ) - 1 ) ) {
			self::$last_error = array( 'message' => 'Embedding API returned an invalid vector.', 'retryable' => false, 'code' => 0 );
			return null;
		}
		$nonzero = false;
		foreach ( $vector as $value ) {
			if ( ( ! is_int( $value ) && ! is_float( $value ) ) || ! is_finite( (float) $value ) ) {
				self::$last_error = array( 'message' => 'Embedding API returned an invalid vector.', 'retryable' => false, 'code' => 0 );
				return null;
			}
			$nonzero = $nonzero || 0.0 !== (float) $value;
		}
		if ( ! $nonzero ) {
			self::$last_error = array( 'message' => 'Embedding API returned a zero vector.', 'retryable' => false, 'code' => 0 );
			return null;
		}
		return $vector;
	}

	/**
	 * Calculate cosine similarity between two vectors.
	 *
	 * @param array $a First vector (float array).
	 * @param array $b Second vector (float array).
	 * @return float Similarity score between -1 and 1.
	 */
	public static function cosine_similarity( array $a, array $b ): float {
		$dot    = 0.0;
		$norm_a = 0.0;
		$norm_b = 0.0;
		$count  = min( count( $a ), count( $b ) );

		for ( $i = 0; $i < $count; $i++ ) {
			$dot    += $a[ $i ] * $b[ $i ];
			$norm_a += $a[ $i ] * $a[ $i ];
			$norm_b += $b[ $i ] * $b[ $i ];
		}

		$denom = sqrt( $norm_a ) * sqrt( $norm_b );

		if ( $denom == 0 ) {
			return 0.0;
		}

		return $dot / $denom;
	}

	/**
	 * Perform semantic search across entries with embeddings.
	 *
	 * Embeds the query, computes cosine similarity against all provided
	 * entries, and returns them sorted by similarity (descending).
	 *
	 * @param string $query   The search query.
	 * @param array  $entries Entries with 'embedding' field (parsed float array).
	 * @return array Entries sorted by similarity with 'similarity' field added.
	 */
	public static function search( string $query, array $entries ): array {
		$query_embedding = self::embed( $query );

		if ( ! $query_embedding ) {
			return array();
		}

		$scored = array();

		foreach ( $entries as $entry ) {
			$vector = $entry['embedding'] ?? null;
			if ( ! is_array( $vector ) || count( $vector ) !== count( $query_embedding )
				|| array_keys( $vector ) !== array_keys( $query_embedding ) ) {
				continue;
			}
			$nonzero = false;
			foreach ( $vector as $value ) {
				if ( ( ! is_int( $value ) && ! is_float( $value ) ) || ! is_finite( (float) $value ) ) {
					continue 2;
				}
				$nonzero = $nonzero || 0.0 !== (float) $value;
			}
			if ( ! $nonzero ) {
				continue;
			}

			$similarity = self::cosine_similarity( $query_embedding, $vector );

			// Remove the raw embedding from the output.
			unset( $entry['embedding'] );
			$entry['similarity'] = round( $similarity, 4 );
			$scored[] = $entry;
		}

		// Sort by similarity descending.
		usort( $scored, function ( $a, $b ) {
			return $b['similarity'] <=> $a['similarity'];
		} );

		return $scored;
	}

	/** Search text matches first, then semantic matches; usable before indexing completes. */
	public static function search_entries( string $query, array $filters = array(), int $limit = 20, float $min_similarity = -1.0 ): array {
		$limit = max( 1, min( 100, $limit ) );
		$text_args = array_merge( $filters, array( 'search' => $query, 'limit' => 100 ) );
		$text = Botcreds_Memory_DB::list_entries( $text_args );
		$matches = Botcreds_Memory_Access_Control::filter_entries( $text['entries'] );
		foreach ( $matches as &$entry ) {
			$entry['match_type'] = 'text';
		}
		unset( $entry );
		if ( self::is_enabled() ) {
			$candidates = Botcreds_Memory_Access_Control::filter_entries( Botcreds_Memory_DB::get_entries_with_embeddings( $filters ) );
			if ( ! empty( $filters['tags'] ) ) {
				$candidates = array_values( array_filter( $candidates, function ( $entry ) use ( $filters ) {
					return ! array_diff( $filters['tags'], $entry['tags'] ?? array() );
				} ) );
			}
			foreach ( self::search( $query, $candidates ) as $entry ) {
				if ( $entry['similarity'] < $min_similarity ) {
					continue;
				}
				$entry['match_type'] = 'semantic';
				$matches[] = $entry;
			}
		}
		$unique = array();
		foreach ( $matches as $entry ) {
			if ( ! isset( $unique[ $entry['id'] ] ) ) {
				$unique[ $entry['id'] ] = $entry;
			}
		}
		return array_slice( array_values( $unique ), 0, $limit );
	}

	/**
	 * Schedule an embedding generation for an entry.
	 * Coalesces writes into a shared bounded worker; legacy per-entry cron callbacks remain supported.
	 *
	 * @param int $entry_id The entry ID to embed.
	 */
	public static function schedule_embed( int $entry_id ): void {
		if ( ! self::is_enabled() ) {
			return;
		}

		// Missing rows are the durable queue; do not create an unbounded cron event per write.
		Botcreds_Memory_Backfill::wake();
	}

	/**
	 * WP-Cron callback: generate and store embedding for a single entry.
	 *
	 * @param int $entry_id The entry ID.
	 */
	public static function cron_embed_entry( int $entry_id ): void {
		Botcreds_Memory_Backfill::run( $entry_id );
	}

	/** Run a bounded durable batch instead of advancing past failed rows. */
	public static function cron_backfill(): void {
		Botcreds_Memory_Backfill::run();
	}

	public static function start_backfill(): void {
		Botcreds_Memory_Backfill::start();
	}

	/**
	 * Log a debug message when WP_DEBUG is enabled.
	 *
	 * @param string $message The message to log.
	 */
	private static function log( string $message ): void {
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			error_log( '[BotCreds Memory] ' . $message );
		}
	}
}
