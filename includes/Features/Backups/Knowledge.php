<?php
/**
 * Knowledge entries for backup findings.
 *
 * @package Helix
 */

namespace Helix\Features\Backups;

defined( 'ABSPATH' ) || exit;

/**
 * Fix guides keyed backups.<check>.
 */
final class Knowledge {

	/**
	 * Entries.
	 *
	 * @return array
	 */
	public static function entries() {
		$docs = array( __( 'WordPress: Backing up your site', 'helix' ), 'https://developer.wordpress.org/advanced-administration/security/backup/' );
		return array(
			'backups.no_recent'   => array(
				'title'   => __( 'Keep recent backups', 'helix' ),
				'summary' => __( 'There is no recent backup, so a bad update, a hack or a host failure could lose content for good.', 'helix' ),
				'why'     => __( 'A backup is the only undo button for the whole site. One copy on the same server is not enough: if the server fails, the backup goes with it.', 'helix' ),
				'steps'   => array(
					__( 'Open Helix › Backups and choose "Back up now" (full backup).', 'helix' ),
					__( 'Add an off-site destination (S3-compatible storage or FTP) with your own keys and test the connection.', 'helix' ),
					__( 'Turn on a daily or weekly schedule and pick that destination.', 'helix' ),
					__( 'Set "Keep" to at least 7 so you can go back further than yesterday.', 'helix' ),
					__( 'Once a quarter, restore a backup on a staging copy to prove it works.', 'helix' ),
				),
				'docs'    => array( $docs ),
				'effort'  => 'minutes',
				'impact'  => 'high',
				'pillar'  => 'reliability',
			),
			'backups.last_failed' => array(
				'title'   => __( 'Fix a failed backup', 'helix' ),
				'summary' => __( 'The most recent backup did not finish, so the newest restorable copy is older than you think.', 'helix' ),
				'why'     => __( 'Failures usually repeat until the cause is fixed: a full disk, expired storage keys or a folder the server cannot read.', 'helix' ),
				'steps'   => array(
					__( 'Open Helix › Backups and read the error on the failed backup.', 'helix' ),
					__( '"Could not write" errors: free disk space (old backups, logs) or lower the number of local copies kept.', 'helix' ),
					__( 'Upload or verify errors: open Destinations, edit the destination and test the connection.', 'helix' ),
					__( 'ZIP errors: add busy cache folders to the exclusions in the backup settings.', 'helix' ),
					__( 'Run "Back up now" again and wait for the green "Complete" badge.', 'helix' ),
				),
				'docs'    => array( $docs ),
				'effort'  => 'minutes',
				'impact'  => 'high',
				'pillar'  => 'reliability',
			),
			'backups.destination' => array(
				'title'   => __( 'Reconnect a backup destination', 'helix' ),
				'summary' => __( 'Helix could not reach or write to an off-site backup destination.', 'helix' ),
				'why'     => __( 'Without a working off-site copy, a server failure takes the site and its backups with it.', 'helix' ),
				'steps'   => array(
					__( 'Open Helix › Backups › Destinations and choose "Edit" on the destination.', 'helix' ),
					__( 'S3-compatible: check the endpoint, region and bucket name, and that the key may list, write and delete in that bucket.', 'helix' ),
					__( 'FTP: check host, port, user, password and whether the server needs FTPS (TLS) or passive mode.', 'helix' ),
					__( 'If the site keys (salts) in wp-config.php changed, enter the secret again: Helix cannot read credentials saved with the old keys.', 'helix' ),
					__( 'Choose "Test connection", then run a backup to that destination.', 'helix' ),
				),
				'snippet'      => "{\n  \"Version\": \"2012-10-17\",\n  \"Statement\": [{\n    \"Effect\": \"Allow\",\n    \"Action\": [\"s3:PutObject\", \"s3:GetObject\", \"s3:DeleteObject\", \"s3:ListBucket\", \"s3:AbortMultipartUpload\"],\n    \"Resource\": [\"arn:aws:s3:::YOUR-BUCKET\", \"arn:aws:s3:::YOUR-BUCKET/*\"]\n  }]\n}",
				'snippet_lang' => 'json',
				'docs'    => array( array( __( 'AWS: Bucket policies and user permissions', 'helix' ), 'https://docs.aws.amazon.com/AmazonS3/latest/userguide/example-policies-s3.html' ) ),
				'effort'  => 'minutes',
				'impact'  => 'medium',
				'pillar'  => 'reliability',
			),
		);
	}
}
