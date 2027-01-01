<?php
/**
 * On-site full-text search over the knowledge base (no external service).
 *
 * @package Helix
 */

namespace Helix\Features\Assistant;

use Helix\Knowledge\Registry;

defined( 'ABSPATH' ) || exit;

/**
 * Tokenizer + light English/French stemmer + synonym groups + weighted scoring.
 */
final class Search {

	/**
	 * Built index (per request).
	 *
	 * @var array|null
	 */
	private static $index = null;

	/**
	 * Stop words (English + French, accents removed).
	 *
	 * @var string[]
	 */
	const STOP = array(
		'a',
		'an',
		'the',
		'is',
		'are',
		'was',
		'be',
		'my',
		'me',
		'i',
		'we',
		'our',
		'you',
		'your',
		'how',
		'do',
		'does',
		'did',
		'to',
		'of',
		'on',
		'in',
		'for',
		'it',
		'its',
		'this',
		'that',
		'what',
		'why',
		'can',
		'could',
		'should',
		'with',
		'and',
		'or',
		'there',
		'any',
		'about',
		'from',
		'at',
		'by',
		'as',
		'so',
		'please',
		'tell',
		'show',
		'get',
		'have',
		'has',
		'la',
		'le',
		'les',
		'un',
		'une',
		'des',
		'de',
		'du',
		'est',
		'sont',
		'mon',
		'ma',
		'mes',
		'notre',
		'nos',
		'votre',
		'vos',
		'comment',
		'pourquoi',
		'quoi',
		'que',
		'qui',
		'quel',
		'quelle',
		'et',
		'ou',
		'je',
		'il',
		'elle',
		'ce',
		'cette',
		'ces',
		'en',
		'au',
		'aux',
		'pour',
		'par',
		'sur',
		'dans',
		'avec',
		'pas',
		'ne',
		'se',
		'sa',
		'son',
		'ses',
		'y',
		'site',
		'wordpress',
		'helix',
		'not',
		'no',
		'non',
		'stp',
		'svp',
		'moi',
		'nous',
		'vous',
		'faire',
		'fait',
	);

	/**
	 * Synonym groups: canonical => variants (English and French, accents removed, lowercase).
	 * Multi-word variants are joined into the canonical token before tokenizing.
	 *
	 * @return array
	 */
	public static function synonyms() {
		return array(
			'slow'          => array( 'slow', 'slowly', 'speed', 'fast', 'faster', 'sluggish', 'lag', 'load time', 'loading', 'performance', 'lent', 'lente', 'lenteur', 'vitesse', 'rapide', 'ralenti', 'temps de chargement', 'chargement' ),
			'secure'        => array( 'secure', 'security', 'safe', 'hack', 'hacked', 'hacker', 'malware', 'virus', 'attack', 'attacker', 'vulnerable', 'vulnerability', 'securite', 'securise', 'pirate', 'piratage', 'attaque', 'faille' ),
			'update'        => array( 'update', 'updates', 'upgrade', 'outdated', 'old version', 'mise a jour', 'mises a jour', 'mettre a jour', 'maj', 'obsolete', 'ancienne version' ),
			'email'         => array( 'email', 'e-mail', 'mail', 'mails', 'smtp', 'sending', 'not sent', 'arrive', 'arriving', 'not received', 'spam folder', 'envoi', 'recu', 'courriel', 'spf', 'dmarc', 'notification email' ),
			'cron'          => array( 'cron', 'wp-cron', 'scheduled', 'schedule', 'scheduled task', 'tache planifiee', 'taches planifiees', 'planifie', 'planification' ),
			'database'      => array( 'database', 'db', 'mysql', 'mariadb', 'sql', 'table', 'tables', 'base de donnees', 'bdd' ),
			'image'         => array( 'image', 'images', 'photo', 'photos', 'picture', 'media', 'medias', 'upload', 'uploads', 'televersement', 'fichier media' ),
			'cache'         => array( 'cache', 'caching', 'cached', 'mise en cache', 'redis', 'memcached' ),
			'plugin'        => array( 'plugin', 'plugins', 'module tiers' ),
			'theme'         => array( 'theme', 'themes', 'template', 'templates', 'gabarit', 'modele' ),
			'login'         => array( 'login', 'log in', 'sign in', 'password', 'passwords', 'brute force', 'wp-login', 'connexion', 'mot de passe', 'mots de passe', 'identifiant', '2fa', 'two-factor' ),
			'https'         => array( 'https', 'ssl', 'tls', 'certificate', 'certificat', 'padlock', 'cadenas', 'not secure', 'non securise' ),
			'error'         => array( 'error', 'errors', 'fatal', 'crash', 'crashes', 'warning', 'warnings', 'bug', 'broken', 'white screen', 'critical error', 'erreur', 'erreurs', 'plantage', 'ecran blanc', 'panne' ),
			'backup'        => array( 'backup', 'backups', 'sauvegarde', 'sauvegardes', 'restore', 'restaurer' ),
			'seo'           => array( 'seo', 'google', 'search engine', 'search engines', 'index', 'indexing', 'ranking', 'sitemap', 'referencement', 'moteur de recherche', 'moteurs de recherche', 'indexation' ),
			'accessibility' => array( 'accessibility', 'accessible', 'a11y', 'wcag', 'screen reader', 'contrast', 'accessibilite', 'lecteur d ecran', 'contraste' ),
			'memory'        => array( 'memory', 'ram', 'memory limit', 'memoire', 'allowed memory size' ),
			'disk'          => array( 'disk', 'storage', 'disk space', 'space', 'quota', 'disque', 'espace disque', 'stockage' ),
			'xmlrpc'        => array( 'xmlrpc', 'xml-rpc', 'xml rpc', 'jetpack', 'pingback' ),
			'debug'         => array( 'debug', 'wp_debug', 'debogage', 'mode debug' ),
			'user'          => array( 'user', 'users', 'admin', 'admins', 'administrator', 'administrators', 'account', 'accounts', 'role', 'roles', 'utilisateur', 'utilisateurs', 'administrateur', 'compte', 'comptes' ),
			'spam'          => array( 'spam', 'comment', 'comments', 'commentaire', 'commentaires', 'indesirable' ),
			'php'           => array( 'php', 'php version', 'version php' ),
			'redirect'      => array( 'redirect', 'redirects', 'redirection', 'redirections', 'loop', 'boucle' ),
			'link'          => array( 'link', 'links', 'broken link', '404', 'lien', 'liens', 'lien casse', 'liens casses' ),
			'permalink'     => array( 'permalink', 'permalinks', 'url structure', 'rewrite', 'permalien', 'permaliens' ),
			'file'          => array( 'file', 'files', 'permission', 'permissions', 'chmod', 'fichier', 'fichiers', 'droits' ),
			'rest'          => array( 'rest', 'rest api', 'wp-json', 'api', 'ajax', 'admin-ajax' ),
			'header'        => array( 'header', 'headers', 'security headers', 'hsts', 'csp', 'en-tete', 'en-tetes' ),
			'content'       => array( 'content', 'post', 'posts', 'page', 'pages', 'article', 'articles', 'contenu', 'texte' ),
			'clean'         => array( 'clean', 'cleanup', 'clean up', 'optimize', 'optimise', 'bloat', 'revisions', 'transient', 'transients', 'orphan', 'orphaned', 'nettoyer', 'nettoyage', 'optimiser' ),
		);
	}

	/**
	 * Normalize text: lowercase, accents removed, punctuation to spaces, phrases joined.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	public static function normalize( $text ) {
		$text = function_exists( 'remove_accents' ) ? remove_accents( (string) $text ) : (string) $text;
		$text = strtolower( $text );
		$text = preg_replace( "/['’`]/u", ' ', $text );
		$text = preg_replace( '/[^a-z0-9_\-\.\s]/', ' ', $text );
		$text = preg_replace( '/\s+/', ' ', (string) $text );
		return trim( (string) $text );
	}

	/**
	 * Very small English/French suffix stemmer (consistent on both sides of the match).
	 *
	 * @param string $word Word.
	 * @return string
	 */
	public static function stem( $word ) {
		if ( strlen( $word ) <= 4 || preg_match( '/[0-9_.]/', $word ) ) {
			return $word;
		}
		foreach ( array( 'ations', 'ation', 'ements', 'ement', 'ments', 'ment', 'ings', 'ing', 'ies', 'ees', 'ee', 'es', 'ed', 'ly', 's', 'e' ) as $suffix ) {
			$len = strlen( $suffix );
			if ( strlen( $word ) - $len >= 3 && substr( $word, -$len ) === $suffix ) {
				$word = substr( $word, 0, -$len );
				if ( 'ies' === $suffix ) {
					$word .= 'y';
				}
				break;
			}
		}
		return $word;
	}

	/**
	 * Map of stemmed variant => canonical.
	 *
	 * @return array [ phrases => canonical, words => canonical ]
	 */
	private static function synonym_maps() {
		static $maps = null;
		if ( null !== $maps ) {
			return $maps;
		}
		$maps = array(
			'phrases' => array(),
			'words'   => array(),
		);
		foreach ( self::synonyms() as $canonical => $variants ) {
			foreach ( $variants as $v ) {
				$v = self::normalize( $v );
				if ( false !== strpos( $v, ' ' ) ) {
					$maps['phrases'][ $v ] = $canonical;
				} else {
					$maps['words'][ self::stem( $v ) ] = $canonical;
				}
			}
		}
		// Longest phrases first.
		uksort(
			$maps['phrases'],
			static function ( $a, $b ) {
				return strlen( $b ) - strlen( $a );
			}
		);
		return $maps;
	}

	/**
	 * Tokens of a text: stemmed words plus the canonical synonym ("~slow") of each.
	 *
	 * @param string $text Text.
	 * @return string[]
	 */
	public static function tokens( $text, $is_query = false ) {
		$maps = self::synonym_maps();
		if ( $is_query ) {
			// Ambiguous words mapped only when they come from a question (FR "extension" = plugin).
			$maps['words'] += array( 'extension' => 'plugin' );
		}
		$text = ' ' . self::normalize( $text ) . ' ';
		$out  = array();
		foreach ( $maps['phrases'] as $phrase => $canonical ) {
			if ( false !== strpos( $text, ' ' . $phrase . ' ' ) ) {
				$out[] = '~' . $canonical;
				$text  = str_replace( ' ' . $phrase . ' ', ' ', $text );
			}
		}
		foreach ( preg_split( '/[\s\-\.]+/', trim( $text ) ) as $word ) {
			$word = trim( $word, '_' );
			if ( '' === $word || strlen( $word ) < 2 || in_array( $word, self::STOP, true ) ) {
				continue;
			}
			$stem  = self::stem( $word );
			$out[] = $stem;
			if ( isset( $maps['words'][ $stem ] ) ) {
				$out[] = '~' . $maps['words'][ $stem ];
			}
		}
		return $out;
	}

	/**
	 * Query term weights: a literal word that belongs to a synonym group counts less than the
	 * group itself, so "extensions" (FR: plugins) does not over-match "PHP extensions".
	 *
	 * @param string[] $raw Tokens in order (a canonical "~x" follows the word it came from).
	 * @return array term => weight
	 */
	private static function query_weights( array $raw ) {
		$w     = array();
		$count = count( $raw );
		for ( $i = 0; $i < $count; $i++ ) {
			$t = $raw[ $i ];
			if ( '~' === $t[0] ) {
				$w[ $t ] = 1.0;
			} elseif ( isset( $raw[ $i + 1 ] ) && '~' === $raw[ $i + 1 ][0] ) {
				$w[ $t ] = isset( $w[ $t ] ) ? max( $w[ $t ], 0.15 ) : 0.15;
			} else {
				$w[ $t ] = 1.0;
			}
		}
		return $w;
	}

	/**
	 * Canonical topics (synonym groups) mentioned in a text.
	 *
	 * @param string $text Text.
	 * @return string[]
	 */
	public static function topics( $text ) {
		$topics = array();
		foreach ( self::tokens( $text ) as $t ) {
			if ( '~' === $t[0] ) {
				$topics[ substr( $t, 1 ) ] = true;
			}
		}
		return array_keys( $topics );
	}

	/**
	 * Build (or reuse) the index over the knowledge base.
	 *
	 * @return array [ docs => code => [ term => weight ], df => term => n, n => count ]
	 */
	private static function index() {
		if ( null !== self::$index ) {
			return self::$index;
		}
		$docs = array();
		$df   = array();
		foreach ( Registry::all() as $code => $entry ) {
			$fields = array(
				array( str_replace( array( '.', '_', ':', '-' ), ' ', $code ), 3.0 ),
				array( isset( $entry['title'] ) ? $entry['title'] : '', 3.0 ),
				array( isset( $entry['summary'] ) ? $entry['summary'] : '', 2.0 ),
				array( isset( $entry['why'] ) ? $entry['why'] : '', 1.0 ),
				array( isset( $entry['steps'] ) ? implode( ' ', (array) $entry['steps'] ) : '', 0.6 ),
				array( isset( $entry['pillar'] ) ? $entry['pillar'] : '', 1.0 ),
			);
			$terms = array();
			foreach ( $fields as $field ) {
				foreach ( self::tokens( (string) $field[0] ) as $t ) {
					$terms[ $t ] = ( isset( $terms[ $t ] ) ? $terms[ $t ] : 0 ) + $field[1];
				}
			}
			$docs[ $code ] = $terms;
			foreach ( array_keys( $terms ) as $t ) {
				$df[ $t ] = ( isset( $df[ $t ] ) ? $df[ $t ] : 0 ) + 1;
			}
		}
		self::$index = array(
			'docs' => $docs,
			'df'   => $df,
			'n'    => max( 1, count( $docs ) ),
		);
		return self::$index;
	}

	/**
	 * Search the knowledge base.
	 *
	 * @param string $query  Query (EN or FR).
	 * @param array  $args   pillar, limit, boost (code => extra score), min (minimum score).
	 * @return array [ [ code, score, entry ] ] best first.
	 */
	public static function query( $query, array $args = array() ) {
		$index  = self::index();
		$all    = Registry::all();
		$pillar = isset( $args['pillar'] ) ? (string) $args['pillar'] : '';
		$limit  = isset( $args['limit'] ) ? max( 1, (int) $args['limit'] ) : 10;
		$boost  = isset( $args['boost'] ) ? (array) $args['boost'] : array();
		$min    = isset( $args['min'] ) ? (float) $args['min'] : 0.0;
		$raw    = self::tokens( $query, true );
		$terms  = array_unique( $raw );
		$weights = self::query_weights( $raw );
		$needle = strtolower( trim( (string) $query ) );
		$scores = array();

		foreach ( $index['docs'] as $code => $doc ) {
			if ( '' !== $pillar && ( ! isset( $all[ $code ]['pillar'] ) || $all[ $code ]['pillar'] !== $pillar ) ) {
				continue;
			}
			$score = 0.0;
			foreach ( $terms as $t ) {
				if ( isset( $doc[ $t ] ) ) {
					$idf    = log( 1 + $index['n'] / ( 1 + $index['df'][ $t ] ) );
					$tf     = $doc[ $t ];
					$score += ( $tf / ( $tf + 1.2 ) ) * $idf * ( isset( $weights[ $t ] ) ? $weights[ $t ] : 1.0 );
				}
			}
			if ( '' !== $needle && $needle === $code ) {
				$score += 10;
			}
			if ( $score > 0 && isset( $boost[ $code ] ) ) {
				$score += (float) $boost[ $code ];
			}
			if ( $score > $min || ( '' === $needle && '' !== $pillar ) ) {
				$scores[ $code ] = $score;
			}
		}
		arsort( $scores );
		$out = array();
		foreach ( array_slice( $scores, 0, $limit, true ) as $code => $score ) {
			$out[] = array(
				'code'  => $code,
				'score' => round( $score, 3 ),
				'entry' => $all[ $code ],
			);
		}
		return $out;
	}

	/**
	 * Paginated listing with optional search and pillar filter.
	 *
	 * @param string $q        Query.
	 * @param string $pillar   Pillar.
	 * @param int    $page     Page.
	 * @param int    $per_page Per page.
	 * @return array [ items, total ]
	 */
	public static function listing( $q, $pillar, $page, $per_page ) {
		$q = trim( (string) $q );
		if ( '' !== $q ) {
			$rows  = self::query(
				$q,
				array(
					'pillar' => $pillar,
					'limit' => 500,
				)
			);
			$items = array();
			foreach ( $rows as $r ) {
				$items[] = $r['entry'] + array( 'score' => $r['score'] );
			}
		} else {
			$items = array();
			foreach ( Registry::all() as $entry ) {
				if ( '' === $pillar || ( isset( $entry['pillar'] ) && $entry['pillar'] === $pillar ) ) {
					$items[] = $entry;
				}
			}
			usort(
				$items,
				static function ( $a, $b ) {
					return strcmp( $a['code'], $b['code'] );
				}
			);
		}
		$total = count( $items );
		return array(
			'items' => array_slice( $items, ( $page - 1 ) * $per_page, $per_page ),
			'total' => $total,
		);
	}
}
