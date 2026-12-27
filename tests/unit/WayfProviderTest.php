<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Contacts;

use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use OCP\IAppConfig;
use OCP\IURLGenerator;
use OCP\OCM\ICapabilityAwareOCMProvider;
use OCP\OCM\IOCMDiscoveryService;
use Psr\Log\LoggerInterface;
use Test\TestCase;

class WayfProviderTest extends TestCase {
	public function testMeshProvidersAreToldApartByHostAndPort(): void {
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueString')->willReturn('https://directory.example');
		$response = $this->createMock(IResponse::class);
		$response->method('getStatusCode')->willReturn(200);
		$response->method('getBody')->willReturn(json_encode(['federation' => 'mesh', 'servers' => [
			['url' => 'https://Local.Example:8443'],
			['url' => 'https://local.example'],
			['url' => 'https://local.example:443'],
			['url' => 'https://local.example:9443'],
			['url' => 'https://[2001:db8::1]:9443'],
		]]));
		$client = $this->createMock(IClient::class);
		$client->method('get')->willReturn($response);
		$httpClient = $this->createMock(IClientService::class);
		$httpClient->method('newClient')->willReturn($client);
		$discovery = $this->createMock(IOCMDiscoveryService::class);
		$discovery->method('discover')->willReturn($this->createMock(ICapabilityAwareOCMProvider::class));
		$urlGenerator = $this->createMock(IURLGenerator::class);
		$urlGenerator->method('getAbsoluteURL')->willReturn('https://local.example:8443/');
		$cache = $this->createMock(MeshProvidersCache::class);
		$cache->method('getFederations')->willReturn([]);
		$cache->expects($this->once())
			->method('setFederations')
			->willReturnCallback(function (array $federations): void {
				$this->assertSame(
					['[2001:db8::1]:9443', 'local.example', 'local.example:9443'],
					array_column($federations['mesh'], 'fqdn'),
				);
			});

		$provider = new WayfProvider($appConfig, $httpClient, $this->createMock(LoggerInterface::class), $discovery, $urlGenerator, $cache);
		$provider->updateMeshProvidersCache(ConfigLexicon::FEDERATIONS_CACHE_DELTA_EXPIRES);
	}
}
