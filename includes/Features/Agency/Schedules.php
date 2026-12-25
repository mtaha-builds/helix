<?php
/**
 * Scheduled client reports / digests (opt-in, off by default).
 *
 * @package Helix
 */

namespace Helix\Features\Agency;

use Helix\Core\Events;
use Helix\Core\Notifications;

defined( 'ABSPATH' ) || exit;

/**
 * Hourly WP-Cron check (only scheduled while at least one schedule is enabled).
 */
final class Schedules {

	/**
	 * Cron hook.
	 */
	const CRON = 'helix_agency_schedules';

	/**
	 * Max recipients per schedule.
	 */
	const MAX_RECIPIENTS = 10;

	/**
	 * Keep the hourly event in sync with the enabled schedules.
	 *
	 * @return void
	 */
	public static function sync_cron() {
		$need = Repo::ready() && Repo::has_enabled_schedules();
		$next = wp_next_scheduled( self::CRON );
		if ( $need && ! $next ) {
			wp_schedule_event( time() + 120, 'hourly', self::CRON );
		} elseif ( ! $need && $next ) {
			wp_clear_scheduled_hook( self::CRON );
		}
	}

	/**
	 * Validate input.
	 *
	 * @param array $in       Raw.
	 * @param array $existing Existing API row (for partial updates).
	 * @return array|\WP_Error
	 */
	public static function validate( array $in, array $existing = array() ) {
		$v   = array_merge(
			array(
				'name'        => '',
				'template_id' => 0,
				'frequency'   => 'monthly',
				'weekday'     => 1,
				'monthday'    => 1,
				'hour'        => 8,
				'target'      => 'email',
				'recipients'  => array(),
				'channel_id'  => 0,
				'format'      => 'pdf',
				'enabled'     => false,
			),
			$existing,
			$in
		);
		$out = array(
			'name'        => substr( sanitize_text_field( (string) $v['name'] ), 0, 120 ),
			'template_id' => absint( $v['template_id'] ),
			'frequency'   => in_array( $v['frequency'], array( 'weekly', 'monthly' ), true ) ? $v['frequency'] : 'monthly',
			'weekday'     => max( 0, min( 6, (int) $v['weekday'] ) ),
			'monthday'    => max( 1, min( 28, (int) $v['monthday'] ) ),
			'hour'        => max( 0, min( 23, (int) $v['hour'] ) ),
			'target'      => in_array( $v['target'], array( 'email', 'channel' ), true ) ? $v['target'] : 'email',
			'format'      => in_array( $v['format'], Renderer::FORMATS, true ) ? $v['format'] : 'pdf',
			'enabled'     => rest_sanitize_boolean( $v['enabled'] ) ? 1 : 0,
			'channel_id'  => absint( $v['channel_id'] ),
			'recipients'  => array(),
		);
		if ( '' === $out['name'] ) {
			return new \WP_Error( 'helix_agency_name', __( 'Give the schedule a name.', 'helix' ), array( 'status' => 400 ) );
		}
		if ( $out['template_id'] && ! Repo::template( $out['template_id'] ) ) {
			return new \WP_Error( 'helix_agency_template', __( 'That report template no longer exists.', 'helix' ), array( 'status' => 400 ) );
		}
		$recipients = is_array( $v['recipients'] ) ? $v['recipients'] : preg_split( '/[\s,;]+/', (string) $v['recipients'] );
		foreach ( (array) $recipients as $r ) {
			$r = sanitize_email( (string) $r );
			if ( '' !== $r && is_email( $r ) && ! in_array( $r, $out['recipients'], true ) ) {
				$out['recipients'][] = $r;
			}
		}
		$out['recipients'] = array_slice( $out['recipients'], 0, self::MAX_RECIPIENTS );
		if ( 'email' === $out['target'] && ! $out['recipients'] ) {
			return new \WP_Error( 'helix_agency_recipients', __( 'Add at least one valid email address.', 'helix' ), array( 'status' => 400 ) );
		}
		if ( 'channel' === $out['target'] && ( ! $out['channel_id'] || ! Repo::channel_row( $out['channel_id'] ) ) ) {
			return new \WP_Error( 'helix_agency_channel', __( 'Choose a channel to post the digest to.', 'helix' ), array( 'status' => 400 ) );
		}
		$out['next_run_at'] = $out['enabled'] ? self::next_run( $out ) : null;
		return $out;
	}

	/**
	 * Next run (UTC) in the site timezone.
	 *
	 * @param array $s   Schedule fields.
	 * @param int   $now Timestamp.
	 * @return string
	 */
	public static function next_run( array $s, $now = 0 ) {
		$tz  = wp_timezone();
		$now = $now ? $now : time();
		$dt  = new \DateTimeImmutable( '@' . $now );
		$dt  = $dt->setTimezone( $tz );
		if ( 'weekly' === $s['frequency'] ) {
			$days = ( (int) $s['weekday'] - (int) $dt->format( 'w' ) + 7 ) % 7;
			$c    = $dt->setTime( (int) $s['hour'], 0 )->modify( '+' . $days . ' days' );
			if ( $c->getTimestamp() <= $now ) {
				$c = $c->modify( '+7 days' );
			}
		} else {
			$c = $dt->setDate( (int) $dt->format( 'Y' ), (int) $dt->format( 'n' ), (int) $s['monthday'] )->setTime( (int) $s['hour'], 0 );
			if ( $c->getTimestamp() <= $now ) {
				$m = $dt->modify( 'first day of next month' );
				$c = $m->setDate( (int) $m->format( 'Y' ), (int) $m->format( 'n' ), (int) $s['monthday'] )->setTime( (int) $s['hour'], 0 );
			}
		}
		return gmdate( 'Y-m-d H:i:s', $c->getTimestamp() );
	}

	/**
	 * Cron: run due schedules.
	 *
	 * @return int Ran.
	 */
	public static function run_due() {
		if ( ! Repo::ready() ) {
			return 0;
		}
		$n = 0;
		foreach ( Repo::due_schedules() as $row ) {
			self::run( $row );
			++$n;
		}
		self::sync_cron();
		return $n;
	}

	/**
	 * Report config for a schedule.
	 *
	 * @param array $row Schedule row.
	 * @return array
	 */
	private static function config( array $row ) {
		$tpl = $row['template_id'] ? Repo::template( (int) $row['template_id'] ) : null;
		$raw = $tpl ? (array) $tpl['config'] : array();
		if ( ! isset( $raw['period'] ) || 'custom' === $raw['period'] ) {
			$raw['period'] = 'weekly' === $row['frequency'] ? '7d' : '30d';
		}
		$raw['template_id'] = (int) $row['template_id'];
		return ReportData::config( $raw );
	}

	/**
	 * Run one schedule now.
	 *
	 * @param array $row Raw schedule row.
	 * @return array ok, message.
	 */
	public static function run( array $row ) {
		$cfg    = self::config( $row );
		$report = ReportData::build( $cfg );
		$result = 'channel' === $row['target'] ? self::to_channel( $row, $report ) : self::to_email( $row, $report );
		Repo::log_report( $report, $cfg, 'channel' === $row['target'] ? 'digest' : (string) $row['format'], (int) $row['id'] );
		$fields = array(
			'last_run_at' => Repo::now(),
			'last_status' => $result['ok'] ? 'sent' : 'failed',
		);
		if ( (int) $row['enabled'] ) {
			$fields['next_run_at'] = self::next_run( $row, time() + 60 );
		}
		Repo::save_schedule( (int) $row['id'], $fields );
		if ( ! $result['ok'] ) {
			/* translators: %s: schedule name */
			$title = sprintf( __( 'Scheduled report "%s" could not be sent', 'helix' ), $row['name'] );
			Events::emit(
				'agency.schedule_failed',
				'medium',
				$title,
				array(
					'schedule_id' => (int) $row['id'],
					'kb'          => 'agency.schedule_failed',
				)
			);
			Notifications::add(
				array(
					'type'     => 'agency.schedule_failed',
					'severity' => 'medium',
					'title'    => $title,
					'body'     => $result['message'],
					'link'     => admin_url( 'admin.php?page=helix&p=/schedules' ),
					'dedupe'   => 'agency-schedule-' . (int) $row['id'] . '-' . gmdate( 'Ymd' ),
				)
			);
		} else {
			/* translators: %s: schedule name */
			Events::emit( 'agency.schedule_sent', 'info', sprintf( __( 'Scheduled report "%s" sent', 'helix' ), $row['name'] ), array( 'schedule_id' => (int) $row['id'] ) );
		}
		return $result;
	}

	/**
	 * Digest text for channels.
	 *
	 * @param array $report Report.
	 * @return string
	 */
	public static function digest_text( array $report ) {
		$lines = array( $report['meta']['period_label'] );
		foreach ( $report['sections'] as $s ) {
			foreach ( $s['blocks'] as $b ) {
				if ( 'stats' === $b['type'] ) {
					foreach ( array_slice( $b['items'], 0, 4 ) as $i ) {
						$lines[] = $i[0] . ': ' . $i[1];
					}
					break;
				}
			}
			if ( count( $lines ) > 12 ) {
				break;
			}
		}
		return implode( "\n", $lines );
	}

	/**
	 * Post a digest to a channel.
	 *
	 * @param array $row    Schedule.
	 * @param array $report Report.
	 * @return array
	 */
	private static function to_channel( array $row, array $report ) {
		$channel = Repo::channel_row( (int) $row['channel_id'] );
		if ( ! $channel ) {
			return array(
				'ok'      => false,
				'message' => __( 'The channel of this schedule was deleted.', 'helix' ),
			);
		}
		$score = $report['meta']['score'];
		/* translators: 1: report title, 2: score */
		$title  = null === $score ? $report['meta']['title'] : sprintf( __( '%1$s — health score %2$d/100', 'helix' ), $report['meta']['title'], $score );
		$result = Dispatcher::send_now(
			$channel,
			array(
				'type'     => 'agency.digest',
				'severity' => 'info',
				'title'    => $title,
				'text'     => self::digest_text( $report ),
				'link'     => admin_url( 'admin.php?page=helix&p=/reports-builder' ),
			),
			(int) $row['id']
		);
		return array(
			'ok'      => (bool) $result['ok'],
			'message' => $result['ok'] ? __( 'Digest posted.', 'helix' ) : (string) $result['error'],
		);
	}

	/**
	 * Email the report (HTML body; PDF or Markdown attached when chosen).
	 *
	 * @param array $row    Schedule.
	 * @param array $report Report.
	 * @return array
	 */
	private static function to_email( array $row, array $report ) {
		$recipients = json_decode( (string) $row['recipients'], true );
		$recipients = is_array( $recipients ) ? array_values( array_filter( $recipients, 'is_email' ) ) : array();
		if ( ! $recipients ) {
			return array(
				'ok'      => false,
				'message' => __( 'No valid recipients.', 'helix' ),
			);
		}
		$html        = Renderer::html( $report );
		$attachments = array();
		$tmp         = '';
		if ( in_array( $row['format'], array( 'pdf', 'md' ), true ) ) {
			$out = Renderer::render( $report, (string) $row['format'] );
			$tmp = self::temp_file( $out['filename'], $out['content'] );
			if ( $tmp ) {
				$attachments[] = $tmp;
			}
		}
		$subject = $report['meta']['site_name'] . ' — ' . $report['meta']['title'] . ' (' . $report['meta']['period_label'] . ')';
		$ok      = false;
		$error   = '';
		$catch   = static function ( $err ) use ( &$error ) {
			if ( is_wp_error( $err ) ) {
				$error = $err->get_error_message();
			}
		};
		add_action( 'wp_mail_failed', $catch );
		try {
			$ok = wp_mail( $recipients, wp_strip_all_tags( $subject ), $html, array( 'Content-Type: text/html; charset=UTF-8' ), $attachments );
		} finally {
			remove_action( 'wp_mail_failed', $catch );
			if ( $tmp && file_exists( $tmp ) ) {
				wp_delete_file( $tmp );
			}
		}
		return array(
			'ok'      => (bool) $ok,
			'message' => $ok ? __( 'Report emailed.', 'helix' ) : ( '' !== $error ? $error : __( 'wp_mail() reported a failure.', 'helix' ) ),
		);
	}

	/**
	 * Write a temporary attachment into uploads/helix-agency/ (protected, deleted after sending).
	 *
	 * @param string $name    File name.
	 * @param string $content Bytes.
	 * @return string Path or ''.
	 */
	private static function temp_file( $name, $content ) {
		$up = wp_upload_dir( null, false );
		if ( ! empty( $up['error'] ) ) {
			return '';
		}
		$dir = trailingslashit( $up['basedir'] ) . 'helix-agency';
		if ( ! wp_mkdir_p( $dir ) ) {
			return '';
		}
		if ( ! file_exists( $dir . '/index.php' ) ) {
			file_put_contents( $dir . '/index.php', "<?php\n// Silence.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			file_put_contents( $dir . '/.htaccess', "<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n\tDeny from all\n</IfModule>\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}
		$sub = $dir . '/' . wp_generate_password( 16, false );
		if ( ! wp_mkdir_p( $sub ) ) {
			return '';
		}
		$path = $sub . '/' . sanitize_file_name( $name );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		if ( false === file_put_contents( $path, $content ) ) {
			return '';
		}
		register_shutdown_function(
			static function () use ( $path, $sub ) {
				if ( file_exists( $path ) ) {
					wp_delete_file( $path );
				}
				if ( is_dir( $sub ) ) {
					@rmdir( $sub ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
				}
			}
		);
		return $path;
	}
}
