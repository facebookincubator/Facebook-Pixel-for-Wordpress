<?php
/**
 * Copyright (c) 2014-present, Facebook, Inc. All rights reserved.
 *
 * You are hereby granted a non-exclusive, worldwide, royalty-free license to
 * use, copy, modify, and distribute this software in source code or binary
 * form for use in connection with the web services and APIs provided by
 * Facebook.
 *
 * As with any software that integrates with the Facebook platform, your use
 * of this software is subject to the Facebook Developer Principles and
 * Policies [http://developers.facebook.com/policy/]. This copyright notice
 * shall be included in all copies or substantial portions of the software.
 *
 * THE SOFTWARE IS PROVIDED "AS IS", WITHOUT WARRANTY OF ANY KIND, EXPRESS OR
 * IMPLIED, INCLUDING BUT NOT LIMITED TO THE WARRANTIES OF MERCHANTABILITY,
 * FITNESS FOR A PARTICULAR PURPOSE AND NONINFRINGEMENT. IN NO EVENT SHALL
 * THE AUTHORS OR COPYRIGHT HOLDERS BE LIABLE FOR ANY CLAIM, DAMAGES OR OTHER
 * LIABILITY, WHETHER IN AN ACTION OF CONTRACT, TORT OR OTHERWISE, ARISING
 * FROM, OUT OF OR IN CONNECTION WITH THE SOFTWARE OR THE USE OR OTHER
 * DEALINGS IN THE SOFTWARE.
 *
 */

namespace FacebookPixelPlugin\FacebookAds\Http;

class SimpleRequest extends Request{

  /**
   * @var string
   */
  const DEFAULT_WWWW_BASE_DOMAIN = 'connect.facebook.net';

  /**
   * @param Client $client
   * @param int $timeout_ms Remaining storefront budget in milliseconds.
   */
  public function __construct(Client $client, $timeout_ms = 2000) {
    parent::__construct($client);
    // Settings requests can run while a visitor waits: keep them short.
    // Certificates are checked against the bundled CA file, as for the
    // Graph API.
    $client -> getAdapter()->setOpts( new \ArrayObject(array(
        CURLOPT_CONNECTTIMEOUT => 2,
        CURLOPT_TIMEOUT_MS => max(1, min(2000, $timeout_ms)),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER => true,
        CURLOPT_CAINFO => $client->getCaBundlePath())));
  }

  /**
   * @return string
   */
  public function getDomain() {
    if ($this->domain === null) {
      $this->domain = sprintf(
        "%s",
        self::DEFAULT_WWWW_BASE_DOMAIN);
    }

    return $this->domain;
  }

  /**
   * @return string
   */
  public function getUrl() {
    $delimiter = null;
    if ($this->getQueryParams()->count() ) {
      $delimiter = strpos($this->getPath(), '?') ? '&' : '?';
    }
    return $this->getProtocol().$this->getDomain()
        .'/'.$this->getPath()
        .$delimiter
        .http_build_query($this->getQueryParams()->export(), '', '&');
  }
}
