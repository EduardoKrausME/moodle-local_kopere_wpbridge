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
 * woocommerce_client_test.php
 *
 * @package   local_kopere_wpbridge
 * @copyright 2026 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_kopere_wpbridge;

use advanced_testcase;
use curl;
use local_kopere_wpbridge\api\woocommerce_client;

/**
 * Tests for WooCommerce HTTP requests.
 *
 * @covers \local_kopere_wpbridge\api\woocommerce_client
 */
final class woocommerce_client_test extends advanced_testcase {
    /**
     * GET and POST credentials are passed outside the request URL.
     */
    public function test_credentials_are_not_in_url(): void {
        global $CFG;

        $this->resetAfterTest();
        require_once($CFG->libdir . "/filelib.php");
        set_config("storeurl", "https://example.com/shop", "local_kopere_wpbridge");
        set_config("consumerkey", "testkey", "local_kopere_wpbridge");
        set_config("consumersecret", "testsecret", "local_kopere_wpbridge");

        $http = $this->createMock(curl::class);
        $http->method("get_info")->willReturn(["http_code" => 200]);
        $http->method("getResponse")->willReturn([]);
        $http->expects($this->once())->method("get")->willReturnCallback(
            function ($url, $params, $options): string {
                $this->assertSame("https://example.com/shop/wp-json/wc/v3/products", $url);
                $this->assertArrayNotHasKey("consumer_key", $params);
                $this->assertArrayNotHasKey("consumer_secret", $params);
                $this->assert_request_options($options);
                return "[]";
            }
        );
        $http->expects($this->once())->method("post")->willReturnCallback(
            function ($url, $params, $options): string {
                $this->assertSame("https://example.com/shop/wp-json/wc/v3/webhooks/11", $url);
                $this->assert_request_options($options);
                $this->assertSame("signingsecret", json_decode($params, true)["secret"]);
                return "{\"id\":11}";
            }
        );

        $client = $this->getMockBuilder(woocommerce_client::class)->onlyMethods(["create_curl"])->getMock();
        $client->method("create_curl")->willReturn($http);
        $client->test_connection();
        $client->update_webhook(11, "https://example.com/webhook", "signingsecret");
    }

    /**
     * Check the HTTP authentication and compatibility options.
     *
     * @param array $options cURL options.
     */
    private function assert_request_options(array $options): void {
        $this->assertSame(CURLAUTH_BASIC, $options["CURLOPT_HTTPAUTH"]);
        $this->assertSame("testkey:testsecret", $options["CURLOPT_USERPWD"]);
        $this->assertFalse($options["CURLOPT_FOLLOWLOCATION"]);
        $this->assertFalse($options["CURLOPT_SSL_VERIFYPEER"]);
        $this->assertFalse($options["CURLOPT_SSL_VERIFYHOST"]);
    }
}
