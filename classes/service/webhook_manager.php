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
 * webhook_manager.php
 *
 * @package   local_kopere_wpbridge
 * @copyright 2026 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_kopere_wpbridge\service;

use core\exception\coding_exception;
use core\exception\moodle_exception;
use core\lock\lock_config;
use dml_exception;
use Exception;
use local_kopere_wpbridge\api\woocommerce_client;
use moodle_url;
use Random\RandomException;
use Throwable;

/**
 * Helper class for webhook token generation and webhook synchronization.
 */
class webhook_manager {
    /**
     * Ensure a persistent token exists and return it.
     *
     * @return string
     * @throws RandomException
     * @throws dml_exception
     */
    public static function ensure_token(): string {
        $token = get_config("local_kopere_wpbridge", "webhooktoken");
        if ($token != "") {
            return $token;
        }

        $token = bin2hex(random_bytes(20));
        set_config("webhooktoken", $token, "local_kopere_wpbridge");
        return $token;
    }

    /**
     * Build the Moodle webhook URL with token.
     *
     * @return string
     * @throws RandomException
     * @throws coding_exception
     * @throws moodle_exception
     * @throws dml_exception
     */
    public static function get_webhook_url(): string {
        global $CFG;

        $url = new moodle_url("/local/kopere_wpbridge/webhooks.php", [
            "token" => self::ensure_token(),
        ]);

        return $CFG->wwwroot . $url->out_as_local_url(false);
    }

    /**
     * Test the WooCommerce connection and ensure remote webhooks exist.
     *
     * @return void
     * @throws Exception
     */
    public static function after_settings_save(): void {
        try {
            $client = new woocommerce_client();
            $client->test_connection();
            self::synchronize_webhooks($client);

            set_config("connectionstatus", "ok", "local_kopere_wpbridge");
            set_config(
                "connectionmessage",
                get_string("settings_testok", "local_kopere_wpbridge"),
                "local_kopere_wpbridge"
            );
            set_config("lasttesttime", time(), "local_kopere_wpbridge");
        } catch (Throwable $exception) {
            set_config("webhookssynchronized", 0, "local_kopere_wpbridge");
            set_config("connectionstatus", "failed", "local_kopere_wpbridge");
            set_config(
                "connectionmessage",
                get_string("settings_testfailed", "local_kopere_wpbridge", $exception->getMessage()),
                "local_kopere_wpbridge"
            );
            set_config("lasttesttime", time(), "local_kopere_wpbridge");
        }
    }

    /**
     * Verify the WooCommerce webhook signature.
     *
     * @param string $rawbody Raw POST body.
     * @param string $signature Signature received from WooCommerce.
     * @return bool
     * @throws dml_exception
     */
    public static function verify_request_signature(string $rawbody, string $signature): bool {
        $secret = (string) get_config("local_kopere_wpbridge", "webhooksecret");
        $token = (string) get_config("local_kopere_wpbridge", "webhooktoken");

        if ($secret == "" || $token == "" || hash_equals($token, $secret) || $signature == "") {
            return false;
        }

        $expected = base64_encode(hash_hmac("sha256", $rawbody, $secret, true));
        return hash_equals($expected, $signature);
    }

    /**
     * Check whether webhook provisioning or migration is pending.
     *
     * @return bool
     */
    public static function needs_synchronization(): bool {
        $secret = (string) get_config("local_kopere_wpbridge", "webhooksecret");
        $token = (string) get_config("local_kopere_wpbridge", "webhooktoken");
        return $secret == "" || $token == "" || hash_equals($token, $secret) ||
            !get_config("local_kopere_wpbridge", "webhookssynchronized");
    }

    /**
     * Provision or update webhooks, optionally rotating the signing secret.
     *
     * The local secret is persisted before contacting WooCommerce so a partial
     * remote failure can be retried with the same secret. Legacy signatures are
     * never accepted while migration is pending.
     *
     * @param woocommerce_client $client API client.
     * @param bool $rotate Whether to rotate the signing secret.
     * @return void
     */
    public static function synchronize_webhooks(woocommerce_client $client, bool $rotate = false): void {
        $factory = lock_config::get_lock_factory("local_kopere_wpbridge");
        $lock = $factory->get_lock("webhook_configuration", 30);
        if (!$lock) {
            throw new moodle_exception("error_locktimeout", "local_kopere_wpbridge");
        }

        try {
            set_config("webhookssynchronized", 0, "local_kopere_wpbridge");
            $token = self::ensure_token();
            $secret = (string) get_config("local_kopere_wpbridge", "webhooksecret");
            if ($rotate || $secret == "" || hash_equals($token, $secret)) {
                $secret = bin2hex(random_bytes(32));
                set_config("webhooksecret", $secret, "local_kopere_wpbridge");
            }

            self::ensure_webhooks($client, $secret);
            set_config("webhookssynchronized", 1, "local_kopere_wpbridge");
        } finally {
            $lock->release();
        }
    }

    /**
     * Reconcile the required webhooks without creating duplicates on migration.
     *
     * @param woocommerce_client $client API client.
     * @param string $secret Independent signing secret.
     * @return void
     */
    protected static function ensure_webhooks(woocommerce_client $client, string $secret): void {
        $webhooks = $client->list_webhooks();
        $deliveryurl = self::get_webhook_url();

        foreach (["order.created", "order.updated"] as $topic) {
            $id = 0;
            $matching = [];
            foreach ($webhooks as $webhook) {
                if (($webhook["topic"] ?? "") != $topic || ($webhook["delivery_url"] ?? "") != $deliveryurl) {
                    continue;
                }

                $remoteid = (int) ($webhook["id"] ?? 0);
                if ($remoteid <= 0) {
                    throw new moodle_exception("error_configmissing", "local_kopere_wpbridge");
                }

                $matching[$remoteid] = $webhook["status"] ?? "disabled";
                if (!$id || $matching[$remoteid] == "active") {
                    $id = $remoteid;
                }
            }

            foreach ($matching as $remoteid => $status) {
                // Restore one required webhook if none is active; do not reactivate inactive duplicates.
                $status = $remoteid == $id ? "active" : $status;
                $updated = $client->update_webhook($remoteid, $deliveryurl, $secret, $status);
                if ((int) ($updated["id"] ?? 0) != $remoteid) {
                    throw new moodle_exception("error_configmissing", "local_kopere_wpbridge");
                }
            }

            if (!$id) {
                $created = $client->create_webhook("Moodle " . $topic, $topic, $deliveryurl, $secret);
                $id = (int) ($created["id"] ?? 0);
                if ($id <= 0) {
                    throw new moodle_exception("error_configmissing", "local_kopere_wpbridge");
                }
            }

            $configkey = "webhookid_" . str_replace(".", "_", $topic);
            set_config($configkey, $id, "local_kopere_wpbridge");
        }
    }
}
