<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * sync_webhooks.php
 *
 * @package   local_kopere_wpbridge
 * @copyright 2026 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define("CLI_SCRIPT", true);

require(__DIR__ . "/../../../config.php");
require_once($CFG->libdir . "/clilib.php");

use local_kopere_wpbridge\api\woocommerce_client;
use local_kopere_wpbridge\service\webhook_manager;

[$options, $unrecognized] = cli_get_params(
    ["help" => false, "rotate" => false],
    ["h" => "help"]
);

if ($unrecognized) {
    cli_error(get_string("cliunknowoption", "admin", implode("\n", $unrecognized)));
}

if ($options["help"]) {
    cli_writeln("Synchronize WooCommerce webhooks.\n\nOptions:\n--rotate  Rotate the signing secret.\n-h, --help  Show help.");
    exit(0);
}

try {
    webhook_manager::synchronize_webhooks(new woocommerce_client(), $options["rotate"]);
    cli_writeln(get_string("settings_testok", "local_kopere_wpbridge"));
} catch (Throwable $exception) {
    cli_error(get_string("settings_testfailed", "local_kopere_wpbridge", $exception->getMessage()));
}
