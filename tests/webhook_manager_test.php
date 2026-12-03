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
 * webhook_manager_test.php
 *
 * @package   local_kopere_wpbridge
 * @copyright 2026 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_kopere_wpbridge;

use advanced_testcase;
use local_kopere_wpbridge\api\woocommerce_client;
use local_kopere_wpbridge\service\webhook_manager;

/**
 * Tests for webhook signing and provisioning.
 *
 * @covers \local_kopere_wpbridge\service\webhook_manager
 */
final class webhook_manager_test extends advanced_testcase {
    /**
     * A URL token is not a signing secret.
     */
    public function test_signature_requires_independent_secret(): void {
        $this->resetAfterTest();
        $token = webhook_manager::ensure_token();
        $body = "{\"id\":42}";
        $legacysignature = base64_encode(hash_hmac("sha256", $body, $token, true));

        $this->assertFalse(webhook_manager::verify_request_signature($body, $legacysignature));
        set_config("webhooksecret", $token, "local_kopere_wpbridge");
        $this->assertFalse(webhook_manager::verify_request_signature($body, $legacysignature));

        $secret = bin2hex(random_bytes(32));
        set_config("webhooksecret", $secret, "local_kopere_wpbridge");
        $signature = base64_encode(hash_hmac("sha256", $body, $secret, true));

        $this->assertTrue(webhook_manager::verify_request_signature($body, $signature));
        $this->assertFalse(webhook_manager::verify_request_signature($body, $legacysignature));
        $this->assertFalse(webhook_manager::verify_request_signature($body . " ", $signature));
        $this->assertFalse(webhook_manager::verify_request_signature($body, ""));
    }

    /**
     * Existing webhooks are updated and rotation keeps the URL unchanged.
     */
    public function test_migration_and_rotation(): void {
        $this->resetAfterTest();
        $token = webhook_manager::ensure_token();
        $url = webhook_manager::get_webhook_url();
        $client = $this->createMock(woocommerce_client::class);
        $client->method("list_webhooks")->willReturn([
            ["id" => 11, "topic" => "order.created", "delivery_url" => $url, "status" => "active"],
            ["id" => 12, "topic" => "order.updated", "delivery_url" => $url, "status" => "disabled"],
            ["id" => 13, "topic" => "order.updated", "delivery_url" => "https://example.com/other"],
        ]);
        $client->expects($this->never())->method("create_webhook");
        $client->expects($this->exactly(4))->method("update_webhook")->willReturnCallback(
            function (int $id, string $deliveryurl, string $secret) use ($token, $url): array {
                $this->assertContains($id, [11, 12]);
                $this->assertSame($url, $deliveryurl);
                $this->assertNotSame($token, $secret);
                $this->assertSame(get_config("local_kopere_wpbridge", "webhooksecret"), $secret);
                return ["id" => $id];
            }
        );

        $this->assertTrue(webhook_manager::needs_synchronization());
        webhook_manager::synchronize_webhooks($client);
        $secret = get_config("local_kopere_wpbridge", "webhooksecret");
        $this->assertFalse(webhook_manager::needs_synchronization());

        webhook_manager::synchronize_webhooks($client, true);
        $this->assertNotSame($secret, get_config("local_kopere_wpbridge", "webhooksecret"));
        $this->assertSame($url, webhook_manager::get_webhook_url());
        $this->assertFalse(webhook_manager::needs_synchronization());
    }

    /**
     * A failed provisioning attempt retains its signing secret for retry.
     */
    public function test_failed_migration_can_be_retried(): void {
        $this->resetAfterTest();
        $client = $this->createMock(woocommerce_client::class);
        $client->method("list_webhooks")->willReturn([]);
        $client->method("create_webhook")->willThrowException(new \RuntimeException("Remote failure"));

        try {
            webhook_manager::synchronize_webhooks($client);
            $this->fail("Expected remote failure");
        } catch (\RuntimeException $exception) {
            $this->assertSame("Remote failure", $exception->getMessage());
        }

        $secret = get_config("local_kopere_wpbridge", "webhooksecret");
        $this->assertNotEmpty($secret);
        $this->assertTrue(webhook_manager::needs_synchronization());

        $retry = $this->createMock(woocommerce_client::class);
        $retry->method("list_webhooks")->willReturn([]);
        $retry->expects($this->exactly(2))->method("create_webhook")->willReturnCallback(
            function (string $name, string $topic, string $url, string $signingsecret) use ($secret): array {
                $this->assertSame($secret, $signingsecret);
                return ["id" => $topic == "order.created" ? 11 : 12];
            }
        );
        webhook_manager::synchronize_webhooks($retry);
        $this->assertSame($secret, get_config("local_kopere_wpbridge", "webhooksecret"));
        $this->assertFalse(webhook_manager::needs_synchronization());
    }
}
