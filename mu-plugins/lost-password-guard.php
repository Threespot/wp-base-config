<?php
/**
 * Plugin Name: Lost Password Guard
 * Description: Stops the lost-password form from revealing whether an account exists. WordPress core answers "There is no account with that username or email address." for an unknown account and "Check your email" for a real one, which lets anyone test usernames and email addresses. This drop-in sends both to the same "check your email" page and rewords that page so it doesn't promise an email was sent.
 * Version: 1.0.0
 * Author: Threespot
 *
 * WordPress treats this as intended behavior and won't change it:
 * https://make.wordpress.org/core/handbook/testing/reporting-security-vulnerabilities/#why-are-disclosures-of-usernames-or-user-ids-not-a-security-issue
 * Pen tests still flag it (e.g. Westat, GuidePoint Security, 2026-11-20).
 *
 * Trade-off: a person who mistypes their own email address is told to check
 * their email, but no email arrives. The reworded message covers this.
 *
 * Checked against WordPress 6.8: retrieve_password() in
 * wp-includes/user.php and the 'lostpassword' and 'checkemail' cases in
 * wp-login.php.
 *
 * @package threespot
 */

namespace Threespot\LostPasswordGuard;

// Late priority, so errors added by other plugins (CAPTCHA checks, etc.)
// are already in the list.
add_filter( 'lostpassword_errors', __NAMESPACE__ . '\\hide_unknown_account', PHP_INT_MAX, 2 );
add_filter( 'wp_login_errors', __NAMESPACE__ . '\\reword_confirmation', 10, 1 );

/**
 * Treat an unknown account the same as a known one on the lost-password form.
 *
 * retrieve_password() runs this filter last before it returns. When no
 * account matched, core adds its "no account" error after this filter
 * (code 'invalidcombo'), so removing the error here isn't enough. Instead,
 * this sends the visitor to the same page a real account gets, using the
 * same redirect core uses on success.
 *
 * @param \WP_Error      $errors    Errors so far.
 * @param \WP_User|false $user_data The matching account, or false.
 * @return \WP_Error
 */
function hide_unknown_account( $errors, $user_data ) {
	// A real account: let core send the email as normal.
	if ( $user_data instanceof \WP_User ) {
		return $errors;
	}

	// Only change the public form. retrieve_password() can be called from
	// other places (admin screens, custom forms), which keep core behavior.
	if ( ! did_action( 'login_init' ) ) {
		return $errors;
	}

	// An empty field reveals nothing; keep core's "Please enter..." error.
	if ( $errors->get_error_message( 'empty_username' ) ) {
		return $errors;
	}

	// Core adds this when an email address doesn't match any account.
	$errors->remove( 'invalid_email' );

	// Other errors (a failed CAPTCHA, for example) show for real accounts
	// too, so they reveal nothing. Show them as normal.
	if ( $errors->has_errors() ) {
		return $errors;
	}

	// Same redirect as wp-login.php uses after a successful request.
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- mirrors core.
	$redirect_to = ! empty( $_REQUEST['redirect_to'] ) ? $_REQUEST['redirect_to'] : 'wp-login.php?checkemail=confirm';
	wp_safe_redirect( $redirect_to );
	exit;
}

/**
 * Reword the "check your email" page so it doesn't say an email was sent.
 *
 * @param \WP_Error $errors Messages for the login screen.
 * @return \WP_Error
 */
function reword_confirmation( $errors ) {
	if ( ! $errors instanceof \WP_Error || ! $errors->get_error_message( 'confirm' ) ) {
		return $errors;
	}

	$errors->remove( 'confirm' );
	$errors->add(
		'confirm',
		sprintf(
			'If an account matches that username or email address, we have sent it a link to reset the password. Check your email, then return to the <a href="%s">login page</a>.',
			esc_url( wp_login_url() )
		),
		'message'
	);

	return $errors;
}
