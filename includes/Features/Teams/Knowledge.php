<?php
/**
 * Knowledge entries for the Teams feature.
 *
 * @package Helix
 */

namespace Helix\Features\Teams;

defined( 'ABSPATH' ) || exit;

/**
 * Plain-English guides for the notices this feature raises.
 */
final class Knowledge {

	/**
	 * Entries.
	 *
	 * @return array
	 */
	public static function entries() {
		return array(
			'teams.invoice_overdue'  => array(
				'title'   => __( 'An invoice is overdue', 'helix' ),
				'summary' => __( 'The due date has passed and the invoice is not fully paid.', 'helix' ),
				'why'     => __( 'Late payments are usually forgotten, not refused. A short, friendly reminder within a few days of the due date gets most invoices paid.', 'helix' ),
				'steps'   => array(
					__( 'Open Billing and click the overdue invoice.', 'helix' ),
					__( 'If the money already arrived, click "Record payment" and enter the amount and date. The invoice turns Paid.', 'helix' ),
					__( 'If not, click "Send" again to email the invoice as a reminder, or contact the client yourself.', 'helix' ),
					__( 'If you agreed a new date, edit the due date. If the invoice is no longer owed, void it.', 'helix' ),
				),
				'effort'  => 'minutes',
				'impact'  => 'medium',
				'pillar'  => 'maintenance',
			),
			'teams.plan_drafts'      => array(
				'title'   => __( 'Plan invoices are ready to review', 'helix' ),
				'summary' => __( 'Helix prepared draft invoices for maintenance plans that reached their billing date.', 'helix' ),
				'why'     => __( 'Drafts are never sent on their own, so you can check the amounts before your client sees them.', 'helix' ),
				'steps'   => array(
					__( 'Open Billing and filter by Draft.', 'helix' ),
					__( 'Open each draft, add any extra work, then click Send (email) or "Mark as sent" (if you send it yourself).', 'helix' ),
					__( 'To stop automatic drafts, pause the plan or switch off "Prepare drafts for plans" in Billing settings.', 'helix' ),
				),
				'effort'  => 'minutes',
				'impact'  => 'low',
				'pillar'  => 'maintenance',
			),
			'teams.roles_lockout'    => array(
				'title'   => __( 'Recovering access when team roles get in the way', 'helix' ),
				'summary' => __( 'The Owner always keeps full access. If nobody can reach the Team page, switch team roles off with a constant.', 'helix' ),
				'why'     => __( 'Team roles only narrow what people can do inside Helix. They never change WordPress roles, so turning them off restores the normal "administrators can do everything" behaviour.', 'helix' ),
				'steps'   => array(
					__( 'Ask the Owner (shown on the Team page) to change the permission.', 'helix' ),
					__( 'If the Owner is unavailable, add the line below to wp-config.php above "That\'s all, stop editing". Team roles stop applying immediately.', 'helix' ),
					__( 'Fix the roles on the Team page, then remove the line again.', 'helix' ),
				),
				'snippet'      => "define( 'HELIX_DISABLE_TEAMS', true );",
				'snippet_lang' => 'php',
				'effort'  => 'minutes',
				'impact'  => 'high',
				'pillar'  => 'maintenance',
			),
			'teams.portal_link'      => array(
				'title'   => __( 'Keeping client portal links safe', 'helix' ),
				'summary' => __( 'A portal link works for anyone who has it, like a shared document link.', 'helix' ),
				'why'     => __( 'Portal pages are read-only and hidden from search engines, but they show invoices and the site score. Treat the link like a password.', 'helix' ),
				'steps'   => array(
					__( 'Send the link only to the client contact, not to group chats or public places.', 'helix' ),
					__( 'Give links an expiry date when you can; create a new one when it runs out.', 'helix' ),
					__( 'Revoke a link straight away if it was shared by mistake. It stops working at once.', 'helix' ),
				),
				'effort'  => 'minutes',
				'impact'  => 'medium',
				'pillar'  => 'security',
			),
		);
	}
}
