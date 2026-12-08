<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Sharing Intelligence Template
 *
 * The page shell. js/sharing-intelligence.js fills #st-si-root.
 *
 * @package ShareThisShareButtons
 */

?>
<div class="wrap st-si">
	<header class="st-si-header">
		<p class="st-si-eyebrow"><?php esc_html_e( 'ShareThis', 'sharethis-share-buttons' ); ?></p>
		<h1 class="st-si-title"><?php esc_html_e( 'Sharing Intelligence', 'sharethis-share-buttons' ); ?><sup>&reg;</sup></h1>
		<p class="st-si-lede"><?php esc_html_e( 'Share activity and referral traffic from your share buttons over the last 30 days.', 'sharethis-share-buttons' ); ?></p>
	</header>
	<hr class="wp-header-end">

	<?php if ( 'demo' === $state ) : ?>
		<div class="st-si-empty">
			<h2><?php esc_html_e( 'Not available in this preview', 'sharethis-share-buttons' ); ?></h2>
			<p><?php esc_html_e( 'Sharing Intelligence shows the analytics of your own ShareThis account. Install the plugin on your site to see it.', 'sharethis-share-buttons' ); ?></p>
		</div>
	<?php elseif ( 'disconnected' === $state ) : ?>
		<div class="st-si-empty">
			<h2><?php esc_html_e( 'Connect your ShareThis account', 'sharethis-share-buttons' ); ?></h2>
			<p><?php esc_html_e( 'Set up your share buttons to connect this site to ShareThis. Analytics appear here once people start sharing.', 'sharethis-share-buttons' ); ?></p>
			<p><a class="button button-primary" href="<?php echo esc_url( $settings_url ); ?>"><?php esc_html_e( 'Set up share buttons', 'sharethis-share-buttons' ); ?></a></p>
		</div>
	<?php else : ?>
		<div id="st-si-root" aria-live="polite">
			<div class="st-si-loading">
				<span class="spinner is-active"></span>
				<?php esc_html_e( 'Loading your analytics', 'sharethis-share-buttons' ); ?>
			</div>
		</div>
		<noscript><p><?php esc_html_e( 'Sharing Intelligence needs JavaScript.', 'sharethis-share-buttons' ); ?></p></noscript>
	<?php endif; ?>
</div>
