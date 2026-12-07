<?php
/**
 * Title: Home
 * Slug: local-service/home
 */

if (!defined('ABSPATH')) {
	exit;
}
?>
<!-- wp:group {"align":"full","style":{"spacing":{"padding":{"top":"1rem","bottom":"2.5rem"}}},"layout":{"type":"constrained"}} -->
<div class="wp-block-group alignfull" style="padding-top:1rem;padding-bottom:2.5rem">
	<!-- wp:paragraph {"style":{"typography":{"letterSpacing":"0.08em","textTransform":"uppercase"}},"textColor":"clay-dark","fontSize":"small"} -->
	<p class="has-clay-dark-color has-text-color has-small-font-size" style="letter-spacing:0.08em;text-transform:uppercase">Now booking</p>
	<!-- /wp:paragraph -->

	<!-- wp:heading {"level":1,"fontSize":"x-large"} -->
	<h1 class="wp-block-heading has-x-large-font-size">Work done properly, close to home.</h1>
	<!-- /wp:heading -->

	<!-- wp:paragraph {"fontSize":"large"} -->
	<p class="has-large-font-size">Repairs, upkeep, and the jobs you have been meaning to book. Tell us what needs doing and we will take it from there.</p>
	<!-- /wp:paragraph -->

	<!-- wp:buttons -->
	<div class="wp-block-buttons">
		<!-- wp:button -->
		<div class="wp-block-button"><a class="wp-block-button__link wp-element-button" href="#contact">Request a visit</a></div>
		<!-- /wp:button -->
	</div>
	<!-- /wp:buttons -->
</div>
<!-- /wp:group -->

<!-- wp:group {"align":"full","backgroundColor":"paper","style":{"spacing":{"padding":{"top":"3rem","bottom":"3rem","left":"1.5rem","right":"1.5rem"}}},"layout":{"type":"constrained"}} -->
<div class="wp-block-group alignfull has-paper-background-color has-background" style="padding-top:3rem;padding-right:1.5rem;padding-bottom:3rem;padding-left:1.5rem">
	<!-- wp:heading {"level":2} -->
	<h2 class="wp-block-heading">What we do</h2>
	<!-- /wp:heading -->

	<!-- wp:columns {"align":"wide"} -->
	<div class="wp-block-columns alignwide">
		<!-- wp:column -->
		<div class="wp-block-column">
			<!-- wp:heading {"level":3} -->
			<h3 class="wp-block-heading">Repairs</h3>
			<!-- /wp:heading -->
			<!-- wp:paragraph -->
			<p>The thing that broke, fixed without a fuss.</p>
			<!-- /wp:paragraph -->
		</div>
		<!-- /wp:column -->

		<!-- wp:column -->
		<div class="wp-block-column">
			<!-- wp:heading {"level":3} -->
			<h3 class="wp-block-heading">Maintenance</h3>
			<!-- /wp:heading -->
			<!-- wp:paragraph -->
			<p>A regular visit so small problems stay small.</p>
			<!-- /wp:paragraph -->
		</div>
		<!-- /wp:column -->

		<!-- wp:column -->
		<div class="wp-block-column">
			<!-- wp:heading {"level":3} -->
			<h3 class="wp-block-heading">Call-outs</h3>
			<!-- /wp:heading -->
			<!-- wp:paragraph -->
			<p>When it cannot wait until next week.</p>
			<!-- /wp:paragraph -->
		</div>
		<!-- /wp:column -->
	</div>
	<!-- /wp:columns -->
</div>
<!-- /wp:group -->

<!-- wp:group {"anchor":"contact","align":"full","style":{"spacing":{"padding":{"top":"3rem","bottom":"1rem"}}},"layout":{"type":"constrained"}} -->
<div class="wp-block-group alignfull" id="contact" style="padding-top:3rem;padding-bottom:1rem">
	<!-- wp:heading {"level":2} -->
	<h2 class="wp-block-heading">Book a visit</h2>
	<!-- /wp:heading -->

	<!-- wp:paragraph -->
	<p>Tell us the job, the address, and a time that suits. We reply by email.</p>
	<!-- /wp:paragraph -->

	<!-- wp:paragraph -->
	<p><a href="mailto:hello@example.com">hello@example.com</a></p>
	<!-- /wp:paragraph -->
</div>
<!-- /wp:group -->
