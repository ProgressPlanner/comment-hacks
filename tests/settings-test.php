<?php

namespace EmiliaProjects\WP\Comment\Tests;

use EmiliaProjects\WP\Comment\Admin\Admin;

/**
 * Tests the settings form sanitizer.
 *
 * @covers \EmiliaProjects\WP\Comment\Admin\Admin::options_validate
 */
final class Settings_Test extends TestCase {

	/**
	 * An unchecked checkbox and the plugin version are absent from the form.
	 *
	 * @return void
	 */
	public function test_unchecked_clean_emails_stays_disabled() {
		$admin = new Admin();
		$saved = $admin->options_validate( [ 'mincomlength' => '15' ] );

		$this->assertFalse( $saved['clean_emails'] );
		$this->assertSame( \EMILIA_COMMENT_HACKS_VERSION, $saved['version'] );
		$this->assertFalse( $saved['disable_email_all_commenters'] );
	}

	/**
	 * A checked box still enables clean emails.
	 *
	 * @return void
	 */
	public function test_checked_clean_emails_is_enabled() {
		$admin = new Admin();
		$saved = $admin->options_validate(
			[
				'mincomlength' => '15',
				'clean_emails' => 'on',
			]
		);

		$this->assertTrue( $saved['clean_emails'] );
	}
}
