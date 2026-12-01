<?php
/**
 * Plugin Name:       Dojo Club
 * Description:       Runs a CoderDojo club: sessions, polls, quizzes, personas, library, members and more. Built and tested by CarrickDojo for any dojo.
 * Version:           1.0.0-dev
 * Requires at least: 6.8
 * Requires PHP:      8.3
 * Author:            CarrickDojo
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 */

// This file is the plugin's front door. WordPress reads the header above to
// find the plugin, then runs this file when the plugin is active. It holds no
// features yet: later steps add them one at a time.

declare(strict_types=1);

// A namespace puts our names in their own box, so they can't clash with
// WordPress or other plugins.
namespace DojoClub;

// Stop the file being run directly, outside WordPress.
if (!defined('ABSPATH')) {
	exit;
}

// The plugin's version number, for use in code. Keep in step with the header.
const VERSION = '1.0.0-dev';
