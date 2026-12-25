<?php
/**
 * "Ask Helix": deterministic intent matcher + templates grounded in site data and the guide.
 *
 * No external service is called; every answer is built from this site's Helix data.
 *
 * @package Helix
 */

namespace Helix\Features\Assistant;

use Helix\Diagnostics\Pillars;
use Helix\Knowledge\Registry;

defined( 'ABSPATH' ) || exit;

/**
 * Answers questions.
 */
final class Assistant {

	/**
	 * Topic → pillar for pillar reports.
	 *
	 * @var array
	 */
	const TOPIC_PILLAR = array(
		'slow'          => 'performance',
		'cache'         => 'performance',
		'secure'        => 'security',
		'seo'           => 'seo',
		'accessibility' => 'accessibility',
		'content'       => 'content',
		'update'        => 'maintenance',
	);

	/**
	 * Answer a question.
	 *
	 * @param string $question Question text (≤ 500 chars).
	 * @param array  $context  issue_id, path.
	 * @return array Answer.
	 */
	public static function ask( $question, array $context = array() ) {
		$question = trim( wp_strip_all_tags( (string) $question ) );
		$norm     = Search::normalize( $question );
		$topics   = Search::topics( $question );

		// 1. Explain a specific issue (HLX number in the text, or the issue the panel was opened for).
		if ( preg_match( '/\bhlx-[a-z]{2,4}-\d{1,8}\b/', $norm, $m ) ) {
			return self::explain_issue( strtoupper( $m[0] ) );
		}
		if ( ! empty( $context['issue_id'] ) && ( '' === $norm || preg_match( '/\b(this|it|explain|why|how|fix|cette|ce|explique|pourquoi|comment|corriger)\b/', $norm ) ) ) {
			return self::explain_issue( (int) $context['issue_id'] );
		}
		if ( '' === $norm || preg_match( '/^(hi|hello|hey|help|bonjour|salut|aide|allo)\b|what can you do|que peux tu faire|que sais tu faire/', $norm ) ) {
			return self::help();
		}
		if ( preg_match( '/summar|client|my boss|manager|rapport|resume|recap|synthese|report for|explain (it )?to/', $norm ) ) {
			return self::client_summary();
		}
		if ( preg_match( '/what (has )?changed|what s new|whats new|changes|changed|recent|lately|since (the )?last|this week|qu est ce qui a change|ce qui a change|changement|quoi de neuf|depuis/', $norm ) ) {
			return self::what_changed();
		}
		if ( preg_match( '/fix first|first|priorit|most important|where (do|should) i start|start with|top issue|what should i (do|fix)|par ou commencer|en premier|plus important|urgent|que dois je/', $norm ) ) {
			return self::priorities();
		}
		$fix_verb = (bool) preg_match( '/\b(fix|how do i|how to|how can i|repair|solve|resolve|enable|disable|turn (on|off)|change|corriger|reparer|resoudre|activer|desactiver|comment)\b/', $norm );
		if ( ! $fix_verb ) {
			foreach ( self::TOPIC_PILLAR as $topic => $pillar ) {
				if ( in_array( $topic, $topics, true ) ) {
					return self::pillar_report( $pillar, $question );
				}
			}
		}
		if ( preg_match( '/\b(health\w*|score|rating|grade|overall|status|etat|sante|note|bilan)\b|how is (my|the) site|how am i doing/', $norm ) ) {
			return self::health();
		}
		if ( preg_match( '/\b(version|versions|host|hosting|hebergeur|hebergement|environment|environnement|stack)\b/', $norm ) && ! $fix_verb ) {
			return self::environment();
		}
		return self::how_to( $question );
	}

	/* ------------------------------------------------------------------ helpers */

	/**
	 * Base answer shape.
	 *
	 * @param string $intent     Intent id.
	 * @param string $confidence high|medium|low.
	 * @return array
	 */
	private static function answer( $intent, $confidence = 'high' ) {
		return array(
			'intent'     => $intent,
			'confidence' => $confidence,
			'unsure'     => 'low' === $confidence,
			'blocks'     => array(),
			'links'      => array(),
			'sources'    => array(),
			'followups'  => array(),
		);
	}

	/**
	 * Text block.
	 *
	 * @param string $text Text.
	 * @return array
	 */
	private static function text( $text ) {
		return array(
			'type' => 'text',
			'text' => (string) $text,
		);
	}

	/**
	 * Issues block.
	 *
	 * @param array  $issues Issue rows.
	 * @param string $title  Title.
	 * @return array
	 */
	private static function issues( array $issues, $title = '' ) {
		return array(
			'type'  => 'issues',
			'title' => $title,
			'items' => array_values( $issues ),
		);
	}

	/**
	 * Guides block from codes.
	 *
	 * @param string[] $codes Codes.
	 * @param string   $title Title.
	 * @return array|null
	 */
	private static function guides( array $codes, $title = '' ) {
		$items = array();
		foreach ( array_unique( $codes ) as $code ) {
			$e = Registry::get( $code );
			if ( $e ) {
				$items[] = array(
					'code'    => $e['code'],
					'title'   => $e['title'],
					'summary' => $e['summary'],
					'pillar'  => $e['pillar'],
					'effort'  => $e['effort'],
					'impact'  => $e['impact'],
				);
			}
		}
		return $items ? array(
			'type'  => 'guides',
			'title' => $title,
			'items' => $items,
		) : null;
	}

	/**
	 * Human time since a scan.
	 *
	 * @param string $gmt UTC datetime.
	 * @return string
	 */
	private static function ago( $gmt ) {
		$ts = strtotime( $gmt . ' UTC' );
		/* translators: %s: human time difference, e.g. "2 hours". */
		return $ts ? sprintf( __( '%s ago', 'helix' ), human_time_diff( $ts, time() ) ) : '';
	}

	/**
	 * "No scan yet" answer.
	 *
	 * @param string $intent Intent.
	 * @return array
	 */
	private static function no_scan( $intent ) {
		$a             = self::answer( $intent, 'high' );
		$a['blocks'][] = self::text( __( 'Helix has not finished a scan on this site yet, so there is no site data to answer from. Run a scan first; it takes a minute or two and changes nothing on the site.', 'helix' ) );
		$a['links'][]  = array(
			'label' => __( 'Run a scan', 'helix' ),
			'path'  => 'scan',
		);
		return $a;
	}

	/**
	 * Severity summary sentence.
	 *
	 * @param array $sev severity => n.
	 * @return string
	 */
	private static function severity_sentence( array $sev ) {
		$labels = array(
			'critical' => __( 'critical', 'helix' ),
			'high'     => __( 'high', 'helix' ),
			'medium'   => __( 'medium', 'helix' ),
			'low'      => __( 'low', 'helix' ),
			'info'     => __( 'informational', 'helix' ),
		);
		$parts  = array();
		foreach ( $labels as $k => $label ) {
			if ( ! empty( $sev[ $k ] ) ) {
				$parts[] = $sev[ $k ] . ' ' . $label;
			}
		}
		return $parts ? implode( ', ', $parts ) : __( 'none', 'helix' );
	}

	/* ------------------------------------------------------------------ intents */

	/**
	 * What the assistant can do.
	 *
	 * @return array
	 */
	public static function help() {
		$a             = self::answer( 'help' );
		$a['blocks'][] = self::text( __( 'I answer questions about this site using its latest Helix scan, open issues, rating and Helix\'s built-in fix guides. I do not use an external AI service, so I only know what Helix has measured here.', 'helix' ) );
		$a['blocks'][] = array(
			'type'  => 'list',
			'items' => array(
				__( 'Why is my site slow?', 'helix' ),
				__( 'Is my site secure?', 'helix' ),
				__( 'What should I fix first?', 'helix' ),
				__( 'What changed since the last scan?', 'helix' ),
				__( 'Explain HLX-SEC-000001 (any issue number)', 'helix' ),
				__( 'How do I fix "debug mode is on"?', 'helix' ),
				__( 'Summarize the site for my client', 'helix' ),
			),
		);
		$a['followups'] = array( __( 'What should I fix first?', 'helix' ), __( 'Is my site secure?', 'helix' ), __( 'Why is my site slow?', 'helix' ) );
		return $a;
	}

	/**
	 * Explain one issue.
	 *
	 * @param int|string $ref Issue id or number.
	 * @return array
	 */
	public static function explain_issue( $ref ) {
		$issue = SiteState::issue( $ref );
		if ( ! $issue ) {
			$a             = self::answer( 'explain_issue', 'low' );
			$a['blocks'][] = self::text(
				is_string( $ref )
					/* translators: %s: issue number */
					? sprintf( __( 'I could not find issue %s on this site. It may have been from another site or removed by a reset.', 'helix' ), $ref )
					: __( 'I could not find that issue on this site.', 'helix' )
			);
			$a['links'][]  = array(
				'label' => __( 'Open issues', 'helix' ),
				'path'  => 'issues',
			);
			return $a;
		}
		$a     = self::answer( 'explain_issue' );
		$guide = Registry::get( $issue['code'] );
		$rec   = is_array( $issue['recommendation'] ) ? $issue['recommendation'] : array();
		$sev   = $issue['severity'];

		/* translators: 1: issue number, 2: title, 3: severity, 4: confidence */
		$a['blocks'][] = self::text( sprintf( __( '%1$s — %2$s. Severity: %3$s, confidence: %4$s.', 'helix' ), $issue['number'], $issue['title'], $sev, $issue['confidence'] ) );
		$what = ! empty( $rec['what'] ) ? $rec['what'] : ( $guide ? $guide['summary'] : $issue['description'] );
		if ( $what ) {
			$a['blocks'][] = array(
				'type'  => 'section',
				'title' => __( 'What it means', 'helix' ),
				'text'  => (string) $what,
			);
		}
		$why = ! empty( $rec['why'] ) ? $rec['why'] : ( $guide ? $guide['why'] : '' );
		if ( $why ) {
			$a['blocks'][] = array(
				'type'  => 'section',
				'title' => __( 'Why it matters', 'helix' ),
				'text'  => (string) $why,
			);
		}
		if ( ! empty( $rec['current'] ) || ! empty( $rec['suggested'] ) ) {
			$a['blocks'][] = array(
				'type'  => 'stats',
				'items' => array_values(
					array_filter(
						array(
							! empty( $rec['current'] ) ? array( __( 'Now', 'helix' ), is_scalar( $rec['current'] ) ? (string) $rec['current'] : wp_json_encode( $rec['current'] ) ) : null,
							! empty( $rec['suggested'] ) ? array( __( 'Suggested', 'helix' ), is_scalar( $rec['suggested'] ) ? (string) $rec['suggested'] : wp_json_encode( $rec['suggested'] ) ) : null,
						)
					)
				),
			);
		}
		if ( $guide && $guide['steps'] ) {
			$a['blocks'][] = array(
				'type'  => 'steps',
				'title' => __( 'How to fix it', 'helix' ),
				'items' => $guide['steps'],
			);
		} elseif ( ! empty( $rec['how'] ) ) {
			$a['blocks'][] = array(
				'type'  => 'section',
				'title' => __( 'How to fix it', 'helix' ),
				'text'  => (string) $rec['how'],
			);
		}
		if ( $guide && '' !== $guide['snippet'] ) {
			$a['blocks'][] = array(
				'type'     => 'code',
				'code'     => $guide['snippet'],
				'language' => $guide['snippet_lang'],
			);
		}
		$note = Guides::host_note( $issue['code'] );
		if ( '' !== $note ) {
			$a['blocks'][] = array(
				'type' => 'note',
				'text' => $note,
			);
		}
		if ( ! empty( $issue['host_managed'] ) || 'info' === $sev ) {
			$a['blocks'][] = array(
				'type' => 'note',
				'text' => __( 'This is informational: worth knowing, but it does not lower the site\'s health much on its own.', 'helix' ),
			);
		}
		if ( 'possible' === $issue['confidence'] ) {
			$a['blocks'][] = array(
				'type' => 'note',
				'text' => __( 'Helix marks this as "possible": it is based on a heuristic, so check it before acting.', 'helix' ),
			);
		}
		$a['links'][]   = array(
			'label'  => __( 'Open the issue', 'helix' ),
			'path'   => 'issues',
			'params' => array( 'issue' => $issue['id'] ),
		);
		if ( $guide ) {
			$a['links'][] = array(
				'label'  => __( 'Read the full guide', 'helix' ),
				'path'   => '/guides',
				'params' => array( 'code' => $guide['code'] ),
			);
			foreach ( $guide['docs'] as $doc ) {
				$a['links'][] = array(
					'label' => $doc[0],
					'href'  => $doc[1],
				);
			}
		}
		$a['sources'][] = array(
			'type'  => 'issue',
			/* translators: %s: issue number */
			'label' => sprintf( __( 'Issue %s', 'helix' ), $issue['number'] ),
		);
		if ( $guide ) {
			$a['sources'][] = array(
				'type'  => 'kb',
				/* translators: %s: guide title */
				'label' => sprintf( __( 'Guide: %s', 'helix' ), $guide['title'] ),
			);
		} else {
			$a['confidence'] = 'medium';
		}
		$a['followups'] = array( __( 'What should I fix first?', 'helix' ), __( 'What changed since the last scan?', 'helix' ) );
		return $a;
	}

	/**
	 * Overall health.
	 *
	 * @return array
	 */
	public static function health() {
		$snaps = SiteState::snapshots( 1 );
		if ( ! $snaps ) {
			return self::no_scan( 'health' );
		}
		$a      = self::answer( 'health' );
		$rating = SiteState::rating();
		$counts = SiteState::counts();
		if ( null !== $rating['score'] ) {
			$a['blocks'][] = self::text(
				$rating['grade']
					/* translators: 1: score, 2: grade, 3: time since scan */
					? sprintf( __( 'The site scores %1$d out of 100 (grade %2$s). Last scan: %3$s.', 'helix' ), $rating['score'], $rating['grade'], self::ago( $snaps[0]['created_at'] ) )
					/* translators: 1: score, 2: time since scan */
					: sprintf( __( 'The latest scan scored the site %1$d out of 100 (%2$s).', 'helix' ), $rating['score'], self::ago( $snaps[0]['created_at'] ) )
			);
		}
		/* translators: 1: total, 2: breakdown */
		$a['blocks'][] = self::text( sprintf( _n( '%1$d open issue: %2$s.', '%1$d open issues: %2$s.', $counts['total'], 'helix' ), $counts['total'], self::severity_sentence( $counts['severity'] ) ) );
		if ( $rating['pillars'] ) {
			$items = array();
			foreach ( $rating['pillars'] as $p ) {
				$items[] = array( $p['label'], null === $p['score'] ? __( 'Not measured', 'helix' ) : $p['score'] . ' / 100' );
			}
			$a['blocks'][] = array(
				'type'  => 'stats',
				'items' => $items,
			);
		}
		$a['links'][]   = array(
			'label' => __( 'Open the rating', 'helix' ),
			'path'  => '/rating',
		);
		$a['links'][]   = array(
			'label' => __( 'Open issues', 'helix' ),
			'path'  => 'issues',
		);
		$a['sources'][] = array(
			'type'  => 'rating' === $rating['source'] ? 'rating' : 'scan',
			'label' => 'rating' === $rating['source'] ? __( 'Site rating', 'helix' ) : __( 'Latest scan', 'helix' ),
		);
		$a['followups'] = array( __( 'What should I fix first?', 'helix' ), __( 'Summarize the site for my client', 'helix' ) );
		return $a;
	}

	/**
	 * Top priorities.
	 *
	 * @return array
	 */
	public static function priorities() {
		if ( ! SiteState::snapshots( 1 ) ) {
			return self::no_scan( 'priorities' );
		}
		$a      = self::answer( 'priorities' );
		$issues = SiteState::open_issues( array( 'limit' => 30 ) );
		$issues = array_values(
			array_filter(
				$issues,
				static function ( $i ) {
					return 'info' !== $i['severity'];
				}
			)
		);
		if ( ! $issues ) {
			$a['blocks'][] = self::text( __( 'Nothing urgent: there are no open issues above "informational". Keep scanning regularly and keep plugins up to date.', 'helix' ) );
			$a['links'][]  = array(
				'label'  => __( 'See informational items', 'helix' ),
				'path'   => 'issues',
				'params' => array( 'severity' => 'info' ),
			);
			return $a;
		}
		// Rank: severity first, then the guide's impact/effort (high impact, low effort first).
		$impact = array(
			'high'   => 0,
			'medium' => 1,
			'low'    => 2,
		);
		$effort = array(
			'minutes' => 0,
			'hour'    => 1,
			'day'     => 2,
		);
		$sev    = array_flip( SiteState::SEV_ORDER );
		usort(
			$issues,
			static function ( $x, $y ) use ( $impact, $effort, $sev ) {
				$gx = Registry::get( $x['code'] );
				$gy = Registry::get( $y['code'] );
				$kx = array( $sev[ $x['severity'] ], $gx ? $impact[ $gx['impact'] ] : 1, $gx ? $effort[ $gx['effort'] ] : 1 );
				$ky = array( $sev[ $y['severity'] ], $gy ? $impact[ $gy['impact'] ] : 1, $gy ? $effort[ $gy['effort'] ] : 1 );
				return $kx <=> $ky;
			}
		);
		$top           = array_slice( $issues, 0, 5 );
		$a['blocks'][] = self::text( __( 'Start with these. They are ordered by severity, then by how much each fix helps and how quick it is.', 'helix' ) );
		$a['blocks'][] = self::issues( $top );
		$quick         = array();
		foreach ( $top as $i ) {
			$g = Registry::get( $i['code'] );
			if ( $g && 'minutes' === $g['effort'] ) {
				$quick[] = $i['number'];
			}
		}
		if ( $quick ) {
			/* translators: %s: comma-separated issue numbers */
			$a['blocks'][] = self::text( sprintf( __( 'Quick wins (usually minutes): %s.', 'helix' ), implode( ', ', $quick ) ) );
		}
		$a['links'][]   = array(
			'label' => __( 'All open issues', 'helix' ),
			'path'  => 'issues',
		);
		$a['sources'][] = array(
			'type'  => 'issue',
			'label' => __( 'Open issues', 'helix' ),
		);
		$a['sources'][] = array(
			'type'  => 'kb',
			'label' => __( 'Guide effort and impact', 'helix' ),
		);
		/* translators: %s: issue number */
		$a['followups'] = array( sprintf( __( 'Explain %s', 'helix' ), $top[0]['number'] ), __( 'Summarize the site for my client', 'helix' ) );
		return $a;
	}

	/**
	 * Pillar report (why slow, is it secure, SEO, ...).
	 *
	 * @param string $pillar   Pillar.
	 * @param string $question Original question (for guide search).
	 * @return array
	 */
	public static function pillar_report( $pillar, $question ) {
		if ( ! SiteState::snapshots( 1 ) ) {
			return self::no_scan( 'pillar_' . $pillar );
		}
		$a      = self::answer( 'pillar_' . $pillar );
		$labels = Pillars::labels();
		$label  = isset( $labels[ $pillar ] ) ? $labels[ $pillar ] : $pillar;
		$rating = SiteState::rating();
		$issues = SiteState::open_issues(
			array(
				'pillar' => $pillar,
				'limit'  => 8,
			)
		);
		$score  = null;
		foreach ( $rating['pillars'] as $p ) {
			if ( $p['id'] === $pillar ) {
				$score = $p['score'];
			}
		}
		$serious = array_filter(
			$issues,
			static function ( $i ) {
				return in_array( $i['severity'], array( 'critical', 'high' ), true );
			}
		);
		$lead    = '';
		if ( 'security' === $pillar ) {
			$lead = $serious
				? __( 'There are serious security findings to deal with. No tool can prove a site is secure, but these are the known gaps Helix measured.', 'helix' )
				: __( 'Helix found no critical or high security problems. That is a good sign, not a guarantee: keep updates current and use strong logins.', 'helix' );
		} elseif ( 'performance' === $pillar ) {
			$lead = $issues
				? __( 'These measured findings are the most likely reasons the site feels slow. They come from server-side checks and a timed request of the home page, not from real visitors\' devices.', 'helix' )
				: __( 'Helix did not find a performance problem in its server-side checks. If pages still feel slow, the cause may be on the visitor side (large images, scripts) or the network.', 'helix' );
		} else {
			$lead = $issues
				/* translators: %s: pillar label */
				? sprintf( __( 'Open %s findings, most severe first:', 'helix' ), $label )
				/* translators: %s: pillar label */
				: sprintf( __( 'No open %s findings right now.', 'helix' ), $label );
		}
		if ( null !== $score ) {
			/* translators: 1: pillar label, 2: score */
			$lead .= ' ' . sprintf( __( '%1$s score: %2$d / 100.', 'helix' ), $label, $score );
		}
		$a['blocks'][] = self::text( $lead );
		if ( $issues ) {
			$a['blocks'][] = self::issues( $issues );
		}
		$boost = array();
		foreach ( $issues as $i ) {
			$boost[ $i['code'] ] = 2;
		}
		$codes = array();
		foreach ( Search::query(
			$question,
			array(
				'pillar' => $pillar,
				'limit'  => 3,
				'boost'  => $boost,
			)
		) as $r ) {
			$codes[] = $r['code'];
		}
		$g = self::guides( $codes, __( 'Related guides', 'helix' ) );
		if ( $g ) {
			$a['blocks'][] = $g;
		}
		$a['links'][]   = array(
			/* translators: %s: pillar label */
			'label' => sprintf( __( '%s in the rating', 'helix' ), $label ),
			'path'  => '/rating/' . $pillar,
		);
		$a['links'][]   = array(
			'label' => __( 'All open issues', 'helix' ),
			'path'  => 'issues',
		);
		$a['sources'][] = array(
			'type'  => 'issue',
			/* translators: %s: pillar label */
			'label' => sprintf( __( 'Open %s issues', 'helix' ), $label ),
		);
		$a['followups'] = array( __( 'What should I fix first?', 'helix' ), __( 'What changed since the last scan?', 'helix' ) );
		return $a;
	}

	/**
	 * What changed between the last two scans.
	 *
	 * @return array
	 */
	public static function what_changed() {
		$snaps = SiteState::snapshots( 2 );
		if ( ! $snaps ) {
			return self::no_scan( 'what_changed' );
		}
		$a      = self::answer( 'what_changed' );
		$latest = $snaps[0];
		$prev   = isset( $snaps[1] ) ? $snaps[1] : null;
		if ( ! $prev ) {
			$a['blocks'][] = self::text( __( 'Only one scan has finished, so there is nothing to compare yet. Run another scan later to see changes.', 'helix' ) );
		} else {
			$since = $prev['created_at'];
			$delta = ( null !== $latest['health_score'] && null !== $prev['health_score'] ) ? (int) $latest['health_score'] - (int) $prev['health_score'] : null;
			if ( null !== $delta ) {
				$a['blocks'][] = self::text(
					0 === $delta
						/* translators: 1: score, 2: time */
						? sprintf( __( 'The scan score stayed at %1$d between the last two scans (latest %2$s).', 'helix' ), (int) $latest['health_score'], self::ago( $latest['created_at'] ) )
						/* translators: 1: old score, 2: new score, 3: signed change, 4: time */
						: sprintf( __( 'The scan score went from %1$d to %2$d (%3$s) between the last two scans (latest %4$s).', 'helix' ), (int) $prev['health_score'], (int) $latest['health_score'], ( $delta > 0 ? '+' : '' ) . $delta, self::ago( $latest['created_at'] ) )
				);
			}
			if ( $latest['wp_version'] !== $prev['wp_version'] && '' !== $prev['wp_version'] ) {
				/* translators: 1: old version, 2: new version */
				$a['blocks'][] = self::text( sprintf( __( 'WordPress changed from %1$s to %2$s.', 'helix' ), $prev['wp_version'], $latest['wp_version'] ) );
			}
			if ( $latest['php_version'] !== $prev['php_version'] && '' !== $prev['php_version'] ) {
				/* translators: 1: old version, 2: new version */
				$a['blocks'][] = self::text( sprintf( __( 'PHP changed from %1$s to %2$s.', 'helix' ), $prev['php_version'], $latest['php_version'] ) );
			}
			$new      = SiteState::open_issues(
				array(
					'since' => $since,
					'limit' => 10,
				)
			);
			$resolved = SiteState::resolved_since( $since, 10 );
			$a['blocks'][] = $new ? self::issues( $new, __( 'New since the previous scan', 'helix' ) ) : self::text( __( 'No new issues since the previous scan.', 'helix' ) );
			if ( $resolved ) {
				$a['blocks'][] = self::issues( $resolved, __( 'Resolved', 'helix' ) );
			}
			$events = SiteState::events( $since, 6 );
			$items  = array();
			foreach ( $events as $e ) {
				if ( 0 === strpos( $e['type'], 'job.' ) ) {
					continue;
				}
				$items[] = $e['title'] . ' · ' . ( $e['created_at'] ? self::ago( gmdate( 'Y-m-d H:i:s', strtotime( $e['created_at'] ) ) ) : '' );
			}
			if ( $items ) {
				$a['blocks'][] = array(
					'type'  => 'list',
					'title' => __( 'Activity', 'helix' ),
					'items' => $items,
				);
			}
		}
		$a['links'][]   = array(
			'label' => __( 'Compare snapshots', 'helix' ),
			'path'  => 'snapshots',
		);
		$a['sources'][] = array(
			'type'  => 'scan',
			'label' => __( 'Last two scans and the activity log', 'helix' ),
		);
		$a['followups'] = array( __( 'What should I fix first?', 'helix' ), __( 'How healthy is the site?', 'helix' ) );
		return $a;
	}

	/**
	 * Environment facts.
	 *
	 * @return array
	 */
	public static function environment() {
		$a   = self::answer( 'environment' );
		$env = SiteState::environment();
		$a['blocks'][] = array(
			'type'  => 'stats',
			'items' => array(
				array( __( 'WordPress', 'helix' ), $env['wp'] ),
				array( __( 'PHP', 'helix' ), $env['php'] ),
				array( __( 'Database', 'helix' ), $env['db'] ),
				array( __( 'Theme', 'helix' ), $env['theme'] ),
				array( __( 'Active plugins', 'helix' ), (string) $env['plugins'] ),
				array( __( 'Hosting', 'helix' ), $env['wpcom'] ? __( 'WordPress.com (managed)', 'helix' ) : ( $env['local'] ? __( 'Local / development', 'helix' ) : __( 'Self-hosted', 'helix' ) ) ),
				array( __( 'HTTPS', 'helix' ), $env['https'] ? __( 'Yes', 'helix' ) : __( 'No', 'helix' ) ),
			),
		);
		if ( $env['wpcom'] ) {
			$a['blocks'][] = array(
				'type' => 'note',
				'text' => __( 'On WordPress.com, core updates, PHP, caching, SSL and backups are managed by the host. Helix shows those as informational.', 'helix' ),
			);
		}
		$a['links'][]   = array(
			'label' => __( 'Latest snapshot', 'helix' ),
			'path'  => 'snapshots',
		);
		$a['sources'][] = array(
			'type'  => 'env',
			'label' => __( 'Live environment', 'helix' ),
		);
		return $a;
	}

	/**
	 * How to fix X (guide search, grounded in open issues).
	 *
	 * @param string $question Question.
	 * @return array
	 */
	public static function how_to( $question ) {
		$open  = SiteState::open_issues( array( 'limit' => 100 ) );
		$boost = array();
		$by    = array();
		foreach ( $open as $i ) {
			$boost[ $i['code'] ] = 1.5;
			$by[ $i['code'] ][]  = $i;
		}
		$hits = Search::query(
			$question,
			array(
				'limit' => 4,
				'boost' => $boost,
				'min'   => 0.35,
			)
		);
		if ( ! $hits ) {
			$a             = self::answer( 'how_to', 'low' );
			$a['blocks'][] = self::text( __( 'I am not sure. Nothing in Helix\'s guide matches that question closely enough to answer honestly. Try different words (for example "debug mode", "slow", "email not sent"), or ask about an issue number.', 'helix' ) );
			$a['links'][]  = array(
				'label'  => __( 'Search the guides', 'helix' ),
				'path'   => '/guides',
				'params' => array( 'q' => $question ),
			);
			$a['followups'] = array( __( 'What can you do?', 'helix' ), __( 'What should I fix first?', 'helix' ) );
			return $a;
		}
		$top        = $hits[0];
		$confidence = $top['score'] >= 2.5 ? 'high' : ( $top['score'] >= 1.2 ? 'medium' : 'low' );
		$a          = self::answer( 'how_to', $confidence );
		$g          = $top['entry'];
		if ( 'low' === $confidence ) {
			$a['blocks'][] = self::text( __( 'I am not certain this is what you meant, but this guide is the closest match:', 'helix' ) );
		}
		$a['blocks'][] = array(
			'type'  => 'section',
			'title' => $g['title'],
			'text'  => trim( $g['summary'] . ' ' . $g['why'] ),
		);
		if ( isset( $by[ $top['code'] ] ) ) {
			$a['blocks'][] = self::issues( $by[ $top['code'] ], __( 'This applies to your site right now', 'helix' ) );
		}
		if ( $g['steps'] ) {
			$a['blocks'][] = array(
				'type'  => 'steps',
				'title' => __( 'Steps', 'helix' ),
				'items' => $g['steps'],
			);
		}
		if ( '' !== $g['snippet'] ) {
			$a['blocks'][] = array(
				'type'     => 'code',
				'code'     => $g['snippet'],
				'language' => $g['snippet_lang'],
			);
		}
		$note = Guides::host_note( $top['code'] );
		if ( '' !== $note ) {
			$a['blocks'][] = array(
				'type' => 'note',
				'text' => $note,
			);
		}
		$others = array();
		foreach ( array_slice( $hits, 1 ) as $h ) {
			$others[] = $h['code'];
		}
		$og = self::guides( $others, __( 'Other matches', 'helix' ) );
		if ( $og ) {
			$a['blocks'][] = $og;
		}
		$a['links'][] = array(
			'label'  => __( 'Open the guide', 'helix' ),
			'path'   => '/guides',
			'params' => array( 'code' => $top['code'] ),
		);
		foreach ( $g['docs'] as $doc ) {
			$a['links'][] = array(
				'label' => $doc[0],
				'href'  => $doc[1],
			);
		}
		$a['sources'][] = array(
			'type'  => 'kb',
			/* translators: %s: guide title */
			'label' => sprintf( __( 'Guide: %s', 'helix' ), $g['title'] ),
		);
		return $a;
	}

	/**
	 * Client summary as an answer.
	 *
	 * @return array
	 */
	public static function client_summary() {
		if ( ! SiteState::snapshots( 1 ) ) {
			return self::no_scan( 'client_summary' );
		}
		$a             = self::answer( 'client_summary' );
		$sum           = Summary::build();
		$a['blocks'][] = self::text( __( 'Here is a plain-language summary you can edit and send. It uses only this site\'s Helix data.', 'helix' ) );
		$a['blocks'][] = array(
			'type' => 'markdown',
			'text' => $sum['markdown'],
		);
		$a['links'][]   = array(
			'label' => __( 'Edit in Client summary', 'helix' ),
			'path'  => '/client-summary',
		);
		$a['sources'][] = array(
			'type'  => 'scan',
			'label' => __( 'Latest scan, rating and open issues', 'helix' ),
		);
		return $a;
	}
}
