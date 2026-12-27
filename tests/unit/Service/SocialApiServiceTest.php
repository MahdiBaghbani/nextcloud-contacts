<?php

/**
 * SPDX-FileCopyrightText: 2020 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Contacts\Service;

use ChristophWurst\Nextcloud\Testing\TestCase;
use OCA\Contacts\Exception\ContactAlreadyExistsException;
use OCA\Contacts\Service\Social\CompositeSocialProvider;
use OCA\Contacts\Service\Social\ISocialProvider;
use OCA\DAV\CardDAV\CardDavBackend;
use OCA\DAV\CardDAV\ContactsManager;
use OCP\AppFramework\Http;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Constants;
use OCP\Contacts\IManager;
use OCP\Federation\ICloudIdManager;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use OCP\IAddressBook;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\ICreateContactFromString;
use OCP\IURLGenerator;
use OCP\Server;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Sabre\VObject\Reader;

class SocialApiServiceTest extends TestCase {
	private SocialApiService $service;

	/** @var CompositeSocialProvider&MockObject */
	private $socialProvider;
	/** @var IManager&MockObject */
	private $manager;
	/** @var IConfig&MockObject */
	private $config;
	/** @var IClientService&MockObject */
	private $clientService;
	/** @var IURLGenerator&MockObject */
	private $urlGen;
	/** @var ITimeFactory&MockObject */
	private $timeFactory;
	/** @var ImageResizer&MockObject */
	private $imageResizer;
	/** @var LoggerInterface&MockObject */
	private $logger;
	/** @var ContainerInterface&MockObject */
	private $container;
	private bool $ocmReader = false;
	private bool $ocmWrites = false;

	public function allSocialProfileProviders(): array {
		$body = 'the body';
		$imageType = 'image/jpeg';
		$contact = [
			'URI' => '3225c0d5-1bd2-43e5-a08c-4e65eaa406b0',
			'VERSION' => '4.0'
		];
		$connector = $this->createMock(ISocialProvider::class);
		$connector->method('supportsContact')->willReturn(true);
		$connector->method('getImageUrls')->willReturn(['https://https://url1.com/an-url/an-url']);

		$connectorNoSupport = $this->createMock(ISocialProvider::class);
		$connectorNoSupport->method('supportsContact')->willReturn(false);

		$connectorNoUrl = $this->createMock(ISocialProvider::class);
		$connectorNoUrl->method('supportsContact')->willReturn(true);
		$connectorNoUrl->method('getImageUrls')->willReturn([]);

		$addressbookEmpty = $this->createMock(IAddressBook::class);
		$addressbookEmpty
			->method('getUri')
			->willReturn('contacts');
		$addressbookEmpty
			->method('search')
			->willReturn(null);
		$addressbookEmpty
			->method('getPermissions')
			->willReturn(Constants::PERMISSION_UPDATE);

		$addressbook = $this->createMock(IAddressBook::class);
		$addressbook
			->method('getUri')
			->willReturn('contacts');
		$addressbook
			->method('search')
			->willReturn([$contact]);
		$addressbook
			->method('getPermissions')
			->willReturn(Constants::PERMISSION_UPDATE);

		return [
			'no address book found' => [null, [], '', '', Http::STATUS_BAD_REQUEST],
			'no contact found' => [[$addressbookEmpty], [], '', '', Http::STATUS_PRECONDITION_FAILED],
			'no supporting contacts found' => [[$addressbook], [$connectorNoSupport], '', '', Http::STATUS_PRECONDITION_FAILED],
			'no url found' => [[$addressbook], [$connectorNoUrl], '', '', Http::STATUS_BAD_REQUEST],
			'no image found' => [[$addressbook], [$connector], '', '', Http::STATUS_NOT_FOUND],
			'image found' => [[$addressbook], [$connector], $body, $imageType, Http::STATUS_OK]
		];
	}

	public function updateAddressbookProvider(): array {
		return [
			'not user enabled' => ['yes',	'no',	Http::STATUS_FORBIDDEN],
			'not admin allowed' => ['no',	'yes',	Http::STATUS_FORBIDDEN],
			'not allowed, not enabled' => ['no',	'no',	Http::STATUS_FORBIDDEN],
			'allowed and enabled' => ['yes',	'yes',	Http::STATUS_OK],
		];
	}

	protected function setUp(): void {
		parent::setUp();

		$this->manager = $this->createMock(IManager::class);
		$this->config = $this->createMock(IConfig::class);
		$this->socialProvider = $this->createMock(CompositeSocialProvider::class);
		$this->clientService = $this->createMock(IClientService::class);
		$this->urlGen = $this->createMock(IURLGenerator::class);
		$this->timeFactory = $this->createMock(ITimeFactory::class);
		$this->imageResizer = $this->createMock(ImageResizer::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->container = $this->createMock(ContainerInterface::class);
		$this->container
			->method('get')
			->willReturn($this->createMock(ContactsManager::class));
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueBool')->with('core', 'ocm_identity_writes')
			->willReturnCallback(fn (): bool => $this->ocmWrites);
		$this->service = $this->getMockBuilder(SocialApiService::class)
			->setConstructorArgs([
				$this->socialProvider,
				$this->container,
				$this->manager,
				$this->config,
				$this->clientService,
				$this->urlGen,
				$this->timeFactory,
				$this->imageResizer,
				$this->logger,
				$appConfig,
				Server::get(ICloudIdManager::class),
			])
			->onlyMethods(['canReadOcmAddresses'])
			->getMock();
		$this->service->method('canReadOcmAddresses')->willReturnCallback(fn (): bool => $this->ocmReader);
	}

	public function testDeactivatedSocial() {
		$this->config
			->method('getAppValue')
			->willReturn('no');

		$result = $this->service->getSupportedNetworks();
		$this->assertEmpty($result);
	}

	public function testUpdateContactWithoutUpdatePermission() {
		$contact = [
			'URI' => '3225c0d5-1bd2-43e5-a08c-4e65eaa406b0',
			'VERSION' => '4.0'
		];

		$addressBook = $this->createMock(IAddressBook::class);
		$addressBook
			->method('getUri')
			->willReturn('contacts');
		$addressBook
			->method('search')
			->willReturn([$contact]);
		$addressBook
			->method('getPermissions')
			->willReturn(Constants::PERMISSION_READ);

		$this->manager
			->method('getUserAddressBooks')
			->willReturn([$addressBook]);

		$result = $this->service
			->updateContact(
				'contacts',
				'3225c0d5-1bd2-43e5-a08c-4e65eaa406b0',
				null);
		$this->assertEquals(Http::STATUS_FORBIDDEN, $result->getStatus());
	}

	public function testUpdateContactWithDeactivatedSocial() {
		$this->config
			->method('getAppValue')
			->willReturn('no');

		$result = $this->service
			->updateContact(
				'contacts',
				'3225c0d5-1bd2-43e5-a08c-4e65eaa406b0',
				null);
		$this->assertEquals(HTTP::STATUS_FORBIDDEN, $result->getStatus());
	}

	/**
	 * @dataProvider allSocialProfileProviders
	 */
	public function testUpdateContactWithoutNetwork($addressbooks, $providers, $body, $imageType, $status) {
		$this->config
			->method('getAppValue')
			->willReturn('yes');

		$this->manager
			->method('getUserAddressBooks')
			->willReturn($addressbooks);

		$this->socialProvider
			->method('getSocialConnectors')
			->willReturn($providers);

		$response = $this->createMock(IResponse::class);
		$response
			->method('getBody')
			->willReturn($body);
		$response
			->method('getHeader')
			->willReturn($imageType);
		$client = $this->createMock(IClient::class);
		$client
			->method('get')
			->willReturn($response);
		$this->clientService
			->method('newClient')
			->willReturn($client);
		$this->imageResizer
			->expects($body ? $this->once() : $this->never())
			->method('resizeImage')
			->willReturn($body);

		$result = $this->service
			->updateContact(
				'contacts',
				'3225c0d5-1bd2-43e5-a08c-4e65eaa406b0',
				null);
		$this->assertEquals($status, $result->getStatus());
	}

	public function testUpdateContactWithNetworkVersion3() {
		$network = 'mastodon';
		$body = 'the body';
		$imageType = 'image/jpeg';
		$addressBookId = 'contacts';
		$contactId = '3225c0d5-1bd2-43e5-a08c-4e65eaa406b0';
		$contact = [
			'URI' => $contactId,
			'VERSION' => '3.0'
		];

		$this->config
			->method('getAppValue')
			->willReturn('yes');

		$provider = $this->createMock(ISocialProvider::class);
		$provider->method('supportsContact')->willReturn(true);
		$provider->method('getImageUrls')->willReturn(['https://url1.com/an-url']);

		$addressbook = $this->createMock(IAddressBook::class);
		$addressbook
			->method('getUri')
			->willReturn('contacts');
		$addressbook
			->method('search')
			->willReturn([$contact]);
		$addressbook
			->method('getPermissions')
			->willReturn(Constants::PERMISSION_UPDATE);

		$this->manager
			->method('getUserAddressBooks')
			->willReturn([$addressbook]);

		$this->socialProvider
			->method('getSocialConnectors')
			->willReturn([$provider]);

		$this->socialProvider
			->method('getSocialConnector')
			->willReturn($provider);

		$response = $this->createMock(IResponse::class);
		$response
			->method('getBody')
			->willReturn($body);
		$response
			->method('getHeader')
			->willReturn($imageType);
		$client = $this->createMock(IClient::class);
		$client
			->method('get')
			->willReturn($response);
		$this->clientService
			->method('newClient')
			->willReturn($client);
		$this->imageResizer
			->expects($this->once())
			->method('resizeImage')
			->willReturn($body);

		$changes = [
			'URI' => $contact['URI'],
			'VERSION' => $contact['VERSION'],
			'PHOTO;ENCODING=b;TYPE=jpeg;VALUE=BINARY' => base64_encode($body)
		];

		$this->socialProvider
			->expects($this->once())->method('getSocialConnector')->with($network);
		$provider->expects($this->once())->method('supportsContact')->with($contact);
		$addressbook->expects($this->once())->method('createOrUpdate')->with($changes);

		$result = $this->service
			->updateContact(
				$addressBookId,
				$contactId,
				$network);

		$this->assertEquals(Http::STATUS_OK, $result->getStatus());
	}

	public function testUpdateContactWithNetworkVersion4() {
		$network = 'mastodon';
		$body = 'the body';
		$imageType = 'image/jpeg';
		$addressBookId = 'contacts';
		$contactId = '3225c0d5-1bd2-43e5-a08c-4e65eaa406b0';
		$contact = [
			'URI' => $contactId,
			'VERSION' => '4.0'
		];

		$this->config
			->method('getAppValue')
			->willReturn('yes');

		$provider = $this->createMock(ISocialProvider::class);
		$provider->method('supportsContact')->willReturn(true);
		$provider->method('getImageUrls')->willReturn(['https://url1.com/an-url']);

		$addressbook = $this->createMock(IAddressBook::class);
		$addressbook
			->method('getUri')
			->willReturn('contacts');
		$addressbook
			->method('search')
			->willReturn([$contact]);
		$addressbook
			->method('getPermissions')
			->willReturn(Constants::PERMISSION_UPDATE);

		$this->manager
			->method('getUserAddressBooks')
			->willReturn([$addressbook]);

		$this->socialProvider
			->method('getSocialConnectors')
			->willReturn([$provider]);

		$this->socialProvider
			->method('getSocialConnector')
			->willReturn($provider);

		$response = $this->createMock(IResponse::class);
		$response
			->method('getBody')
			->willReturn($body);
		$response
			->method('getHeader')
			->willReturn($imageType);
		$client = $this->createMock(IClient::class);
		$client
			->method('get')
			->willReturn($response);
		$this->clientService
			->method('newClient')
			->willReturn($client);
		$this->imageResizer
			->expects($this->once())
			->method('resizeImage')
			->willReturn($body);

		$changes = [
			'URI' => $contact['URI'],
			'VERSION' => $contact['VERSION'],
			'PHOTO' => 'data:' . $imageType . ';base64,' . base64_encode($body)
		];

		$this->socialProvider
			->expects($this->once())->method('getSocialConnector')->with($network);
		$provider->expects($this->once())->method('supportsContact')->with($contact);
		$addressbook->expects($this->once())->method('createOrUpdate')->with($changes);

		$result = $this->service
			->updateContact(
				$addressBookId,
				$contactId,
				$network);

		$this->assertEquals(Http::STATUS_OK, $result->getStatus());
	}

	public function testUpdateContactWithUnallowedMimeVersion4() {
		$network = 'mastodon';
		$body = 'the body';
		$imageType = 'application/pdf';
		$addressBookId = 'contacts';
		$contactId = '3225c0d5-1bd2-43e5-a08c-4e65eaa406b0';
		$contact = [
			'URI' => $contactId,
			'VERSION' => '4.0'
		];

		$this->config
			->method('getAppValue')
			->willReturn('yes');

		$provider = $this->createMock(ISocialProvider::class);
		$provider->method('supportsContact')->willReturn(true);
		$provider->method('getImageUrls')->willReturn(['https://url1.com/an-url']);

		$addressbook = $this->createMock(IAddressBook::class);
		$addressbook
			->method('getUri')
			->willReturn('contacts');
		$addressbook
			->method('search')
			->willReturn([$contact]);
		$addressbook
			->method('getPermissions')
			->willReturn(Constants::PERMISSION_UPDATE);

		$this->manager
			->method('getUserAddressBooks')
			->willReturn([$addressbook]);

		$this->socialProvider
			->method('getSocialConnectors')
			->willReturn([$provider]);

		$this->socialProvider
			->method('getSocialConnector')
			->willReturn($provider);

		$response = $this->createMock(IResponse::class);
		$response
			->method('getBody')
			->willReturn($body);
		$response
			->method('getHeader')
			->willReturn($imageType);
		$client = $this->createMock(IClient::class);
		$client
			->method('get')
			->willReturn($response);
		$this->clientService
			->method('newClient')
			->willReturn($client);

		$changes = [
			'URI' => $contact['URI'],
			'VERSION' => $contact['VERSION'],
			'PHOTO' => 'data:' . $imageType . ';base64,' . base64_encode($body)
		];

		$this->socialProvider
			->expects($this->once())->method('getSocialConnector')->with($network);
		$provider->expects($this->once())->method('supportsContact')->with($contact);
		$addressbook->expects($this->never())->method('createOrUpdate');

		$result = $this->service
			->updateContact(
				$addressBookId,
				$contactId,
				$network);

		$this->assertEquals(Http::STATUS_UNSUPPORTED_MEDIA_TYPE, $result->getStatus());
	}

	protected function setupAddressbooks() {
		$validContact1 = [
			'UID' => '11111111-1111-1111-1111-111111111111',
			'FN' => 'Valid Contact One',
			'VERSION' => '4.0',
			'X-SOCIALPROFILE' => [['type' => 'someNetwork', 'value' => 'someId1']],
		];
		$validContact2 = [
			'UID' => '22222222-2222-2222-2222-222222222222',
			'FN' => 'Valid Contact Two',
			'VERSION' => '4.0',
			'PHOTO' => 'data:image/jpeg;base64,' . base64_encode('someBody'),
			'X-SOCIALPROFILE' => [['type' => 'someNetwork', 'value' => 'someId2']],
		];
		$emptyContact = [
			'UID' => '00000000-0000-0000-0000-000000000000',
			'FN' => 'Empty Contact',
			'VERSION' => '4.0',
		];
		$invalidContact = [
			'UID' => 'xxxxxxxx-xxxx-xxxx-xxxx-xxxxxxxxxxxx',
			'FN' => 'Invalid Contact',
			'VERSION' => '4.0',
			'X-SOCIALPROFILE' => [['type' => 'someNetwork', 'value' => 'invalidId']],
		];

		$addressbook1 = $this->createMock(IAddressBook::class);
		$addressbook1->method('getUri')->willReturn('contacts1');
		$addressbook2 = $this->createMock(IAddressBook::class);
		$addressbook2->method('getUri')->willReturn('contacts2');

		$searchMap1 = [
			['', ['UID'], ['types' => true], [$validContact1, $invalidContact]],
			['', ['X-SOCIALPROFILE'], ['types' => true], [$validContact1, $invalidContact]],
			[$validContact1['UID'], ['UID'], ['types' => true], [$validContact1]],
			[$invalidContact['UID'], ['UID'], ['types' => true], [$invalidContact]],
		];
		$searchMap2 = [
			['', ['UID'], ['types' => true], [$validContact2, $emptyContact]],
			['', ['X-SOCIALPROFILE'], ['types' => true], [$validContact2]],
			[$validContact2['UID'], ['UID'], ['types' => true], [$validContact2]],
			[$emptyContact['UID'], ['UID'], ['types' => true], [$emptyContact]],
		];
		$addressbook1
			->method('search')
			->will($this->returnValueMap($searchMap1));
		$addressbook1
			->method('getPermissions')
			->willReturn(Constants::PERMISSION_UPDATE);

		$addressbook2
			->method('search')
			->will($this->returnValueMap($searchMap2));
		$addressbook2
			->method('getPermissions')
			->willReturn(Constants::PERMISSION_UPDATE);

		$this->manager
			->method('getUserAddressBooks')
			->willReturn([$addressbook1, $addressbook2]);

		$providerSupportsMap = [
			[$validContact1, true],
			[$emptyContact, false],
			[$invalidContact, false],
			[$validContact2, true]
		];

		$providerUrlMap = [
			[$validContact1, ['https://url1.com/an-url']],
			[$emptyContact, []],
			[$invalidContact, []],
			[$validContact2, ['https://url1.com/an-url']]
		];

		$provider = $this->createMock(ISocialProvider::class);
		$provider->method('getImageUrls')
			->will($this->returnValueMap($providerUrlMap));
		$provider->method('supportsContact')
			->will($this->returnValueMap($providerSupportsMap));

		$this->socialProvider
			->method('getSocialConnectors')
			->willReturn([$provider]);

		$this->socialProvider
			->method('getSocialConnector')
			->willReturn($provider);

		$validResponse = $this->createMock(IResponse::class);
		$validResponse
			->method('getBody')
			->willReturn('someBody');
		$validResponse
			->method('getHeader')
			->willReturn('image/jpeg');

		$client = $this->createMock(IClient::class);
		$client
			->method('get')
			->willReturn($validResponse);
		$this->clientService
			->method('newClient')
			->willReturn($client);
		$this->imageResizer
			->method('resizeImage')
			->willReturn('someBody');
	}

	/**
	 * @dataProvider updateAddressbookProvider
	 */
	public function testUpdateAddressbooks($syncAllowedByAdmin, $bgSyncEnabledByUser, $expected) {
		$this->config
			->method('getAppValue')
			->willReturn($syncAllowedByAdmin);
		$this->config
			->method('getUserValue')
			->willReturn($bgSyncEnabledByUser);
		$this->timeFactory
			->method('getTime')
			->willReturn(10);

		$this->setupAddressbooks();

		if ($syncAllowedByAdmin === 'yes' && $bgSyncEnabledByUser === 'yes') {
			$this->socialProvider
				->expects($this->atLeastOnce())
				->method('getSocialConnectors');
		}

		$this->socialProvider
			->expects($this->never())
			->method('getSocialConnector');

		$result = $this->service->updateAddressBooks('mrstest');

		$this->assertEquals($expected, $result->getStatus());

		if (($syncAllowedByAdmin === 'yes') && ($bgSyncEnabledByUser === 'yes')) {
			$report = $result->getData();
			$this->assertArrayHasKey('0', $report);
			$this->assertArrayHasKey('updated', $report[0]);
			$this->assertContains('Valid Contact One', $report[0]['updated']);
			$this->assertArrayHasKey('checked', $report[0]);
			$this->assertContains('Valid Contact Two', $report[0]['checked']);
			$this->assertArrayHasKey('failed', $report[0]);
			$this->assertArrayHasKey('412', $report[0]['failed']);
			$this->assertContains('Invalid Contact', $report[0]['failed']['412']);
		}
	}

	public function testUpdateAddressbooksTimeout() {
		$this->config
			->method('getAppValue')
			->willReturn('yes');
		$this->config
			->method('getUserValue')
			->willReturn('yes');
		$this->timeFactory
			->method('getTime')
			->willReturnOnConsecutiveCalls(10, 11, 999);

		$this->setupAddressbooks();

		$result = $this->service->updateAddressBooks('msstest');

		$this->assertEquals(Http::STATUS_PARTIAL_CONTENT, $result->getStatus());

		$report = $result->getData();

		$this->assertArrayHasKey('0', $report);
		$this->assertArrayHasKey('stoppedAt', $report[0]);
		$this->assertArrayHasKey('addressBook', $report[0]['stoppedAt']);
		$this->assertArrayHasKey('contact', $report[0]['stoppedAt']);
	}

	/**
	 * @dataProvider updateAddressbookProvider
	 */
	public function testUpdateAddressbooksContinued($syncAllowedByAdmin, $bgSyncEnabledByUser, $expected) {
		$this->config
			->method('getAppValue')
			->willReturn($syncAllowedByAdmin);
		$this->config
			->method('getUserValue')
			->willReturn($bgSyncEnabledByUser);
		$this->timeFactory
			->method('getTime')
			->willReturn(10);

		$this->setupAddressbooks();

		$result = $this->service->updateAddressBooks('mrstest', 'contacts2', '22222222-2222-2222-2222-222222222222');

		$this->assertEquals($expected, $result->getStatus());

		if (($syncAllowedByAdmin === 'yes') && ($bgSyncEnabledByUser === 'yes')) {
			$report = $result->getData();
			$this->assertArrayHasKey('0', $report);
			$this->assertArrayHasKey('updated', $report[0]);
			$this->assertNotContains('Valid Contact One', $report[0]['updated']);
			$this->assertArrayHasKey('checked', $report[0]);
			$this->assertContains('Valid Contact Two', $report[0]['checked']);
		}
	}

	public function testExistsContact() {
		$this->setupAddressbooks();

		// all good:
		$result = $this->service->existsContact('11111111-1111-1111-1111-111111111111', 'contacts1', 'admin');
		$this->assertEquals(true, $result);

		// wrong address book:
		$result = $this->service->existsContact('22222222-2222-2222-2222-222222222222', 'contacts1', 'admin');
		$this->assertEquals(false, $result);

		// invalid contactId:
		$result = $this->service->existsContact('not-existing', 'contacts1', 'admin');
		$this->assertEquals(false, $result);

		// invalid addressbookId:
		$result = $this->service->existsContact('11111111-1111-1111-1111-111111111111', 'not-existing', 'admin');
		$this->assertEquals(false, $result);
	}

	public function testCreateContactPrefersPersonalAddressBook(): void {
		$email = 'mahdi@example.org';
		$name = 'Mahdi';

		$workBook = $this->createMock(ICreateContactFromString::class);
		$workBook->method('getUri')->willReturn('work');
		$workBook->method('isShared')->willReturn(false);
		$workBook->method('getPermissions')->willReturn(Constants::PERMISSION_CREATE);
		$workBook->expects($this->never())->method('createFromString');

		$personalBook = $this->createMock(ICreateContactFromString::class);
		$personalBook->method('getUri')->willReturn(CardDavBackend::PERSONAL_ADDRESSBOOK_URI);
		$personalBook->method('getPermissions')->willReturn(Constants::PERMISSION_CREATE);
		$personalBook->expects($this->once())->method('createFromString');

		$this->manager->method('search')->willReturn([]);
		$this->manager->expects($this->once())
			->method('getUserAddressBooks')
			->willReturn([$workBook, $personalBook]);

		$result = $this->service->createContact('mahdi', 'nextcloud2.docker', $email, $name, 'mahdi');
		$this->assertNotNull($result);
		$this->assertNotEmpty($result['UID']);
		$this->assertSame(CardDavBackend::PERSONAL_ADDRESSBOOK_URI, $result['ADDRESSBOOK_URI']);
	}

	public function testCreateContactFallsBackToWritableOwnedAddressBook(): void {
		$email = 'mahdi@example.org';
		$name = 'Mahdi';

		$sharedBook = $this->createMock(ICreateContactFromString::class);
		$sharedBook->method('getUri')->willReturn('shared');
		$sharedBook->method('isShared')->willReturn(true);
		$sharedBook->method('getPermissions')->willReturn(Constants::PERMISSION_CREATE);

		$readOnlyBook = $this->createMock(ICreateContactFromString::class);
		$readOnlyBook->method('getUri')->willReturn(CardDavBackend::PERSONAL_ADDRESSBOOK_URI);
		$readOnlyBook->method('isShared')->willReturn(false);
		$readOnlyBook->method('getPermissions')->willReturn(0);

		$writableBook = $this->createMock(ICreateContactFromString::class);
		$writableBook->method('getUri')->willReturn('team');
		$writableBook->method('isShared')->willReturn(false);
		$writableBook->method('getPermissions')->willReturn(Constants::PERMISSION_CREATE);
		$writableBook->expects($this->once())->method('createFromString');

		$this->manager->method('search')->willReturn([]);
		$this->manager->expects($this->once())
			->method('getUserAddressBooks')
			->willReturn([$sharedBook, $readOnlyBook, $writableBook]);

		$result = $this->service->createContact('mahdi', 'nextcloud2.docker', $email, $name, 'mahdi');
		$this->assertNotNull($result);
		$this->assertSame('team', $result['ADDRESSBOOK_URI']);
	}

	public function testCreateContactReturnsNullWhenNoSuitableAddressBook(): void {
		$sharedBook = $this->createMock(IAddressBook::class);
		$sharedBook->method('getUri')->willReturn('shared');
		$sharedBook->method('isShared')->willReturn(true);
		$sharedBook->method('getPermissions')->willReturn(Constants::PERMISSION_CREATE);

		$readOnlyBook = $this->createMock(IAddressBook::class);
		$readOnlyBook->method('getUri')->willReturn('readonly');
		$readOnlyBook->method('isShared')->willReturn(false);
		$readOnlyBook->method('getPermissions')->willReturn(0);

		$this->manager->method('search')->willReturn([]);
		$this->manager->expects($this->once())
			->method('getUserAddressBooks')
			->willReturn([$sharedBook, $readOnlyBook]);
		$this->logger->expects($this->once())
			->method('error')
			->with($this->stringContains('No suitable address book found'), $this->anything());

		$result = $this->service->createContact('mahdi', 'nextcloud2.docker', 'mahdi@example.org', 'Mahdi', 'mahdi');
		$this->assertNull($result);
	}

	public static function existingCloudIds(): array {
		return [
			'literal' => ['Renée+_%', '[2001:db8::1]:8443'],
			'issuer' => ['A@https://issuer.example/realms/X', 'cloud.example'],
			'multibyte index boundary' => [str_repeat('é', 126) . 'Dé', 'cloud.example'],
		];
	}

	/** @dataProvider existingCloudIds */
	public function testCreateFederatedContactRejectsExactDuplicate(string $user, string $provider): void {
		$this->ocmReader = true;
		$cloudId = $user . '@' . $provider;
		$this->manager->expects($this->once())->method('search')
			->with(mb_strcut($cloudId, 0, 254), ['CLOUD'], [
				'strict_search' => true,
				'escape_like_param' => false,
				'enumeration' => false,
				'fullmatch' => false,
				'types' => true,
			])
			->willReturn([['CLOUD' => [['value' => $cloudId, 'X-OCM' => '1']]]]);

		$this->manager->expects($this->never())->method('getUserAddressBooks');
		$this->expectException(ContactAlreadyExistsException::class);

		$this->service->createContact($user, $provider, 'mahdi@example.org', 'Mahdi', 'mahdi');
	}

	/**
	 * @testWith ["https://Cloud.Example:443/team@other.example", "cloud.example/team@other.example", ""]
	 *           ["http://Cloud.Example:80/Team", "http://cloud.example/Team", ""]
	 *           ["Cloud.Example", "https://cloud.example:443", "1"]
	 *           ["[2001:DB8::A]", "https://[2001:db8::a]:443", "1"]
	 *           ["[2001:DB8::A]", "[2001:db8::a]:443", "1"]
	 *           ["[2001:DB8::A]:443", "[2001:db8::a]", "1"]
	 */
	public function testDuplicateInAnotherBookWithMixedCaseHost(string $stored, string $provider, string $marker): void {
		$this->manager->expects($this->never())->method('getUserAddressBooks');
		$this->manager->expects($this->exactly(2))->method('search')
			->willReturnCallback(static function (string $pattern, array $properties, array $options) use ($stored, $marker): array {
				self::assertSame(['CLOUD'], $properties);
				if ($options['strict_search'] ?? false) {
					return [];
				}
				self::assertFalse($options['escape_like_param']);
				self::assertSame('A\\_B@%', $pattern);
				return [
					['addressbook-key' => 'personal', 'CLOUD' => ['a_B@cloud.example/team@other.example']],
					['addressbook-key' => 'work', 'CLOUD' => [
						['value' => 'other@cloud.example'],
						['value' => 'A_B@' . $stored, 'type' => 'HOME', 'X-OCM' => $marker],
					]],
				];
			});

		$this->ocmReader = true;
		$this->expectException(ContactAlreadyExistsException::class);

		$this->service->createContact('A_B', $provider, 'a@example.org', 'A', 'mahdi');
	}

	public function testCreateFederatedContactSkipsSystemAddressBook(): void {
		$systemBook = $this->createMock(ICreateContactFromString::class);
		$systemBook->method('isSystemAddressBook')->willReturn(true);
		$systemBook->method('getPermissions')->willReturn(Constants::PERMISSION_CREATE);
		$systemBook->expects($this->never())->method('createFromString');

		$this->manager->method('search')->willReturn([]);
		$this->manager
			->expects($this->once())
			->method('getUserAddressBooks')
			->willReturn([$systemBook]);

		$this->logger
			->expects($this->once())
			->method('error')
			->with($this->stringContains('No suitable address book found'), $this->anything());

		$result = $this->service->createContact('mahdi', 'nextcloud2.docker', 'mahdi@example.org', 'Mahdi', 'mahdi');
		$this->assertNull($result);
	}

	public static function distinctCloudIds(): array {
		$prefix = str_repeat('é', 240);
		return [
			'prefix, case and port' => ['Bob', ['ABob@cloud.example', 'bob@cloud.example', 'Bob@cloud.example:8443']],
			'literal wildcard characters' => ['A_%+é', ['Axx+é@cloud.example']],
			'opaque issuer' => ['A@https://issuer/Realm', [
				'A@issuer/Realm@cloud.example',
				'A@https://issuer/realm@cloud.example',
				'A@https://Issuer/Realm@cloud.example',
			]],
			'same index prefix' => [$prefix . 'A', [$prefix . 'B@cloud.example']],
		];
	}

	/**
	 * @dataProvider distinctCloudIds
	 */
	public function testCreateFederatedContactPersistsOnlyTheInvitedPair(string $user, array $otherIds): void {
		$cloudId = $user . '@cloud.example';
		$this->ocmReader = $this->ocmWrites = true;
		$contactsBook = $this->createMock(ICreateContactFromString::class);
		$contactsBook->method('getUri')->willReturn('contacts');
		$contactsBook->method('getPermissions')->willReturn(Constants::PERMISSION_CREATE);
		$card = null;
		$contactsBook->expects($this->once())->method('createFromString')
			->willReturnCallback(static function (string $uri, string $data) use (&$card): void {
				$card = Reader::read($data);
				self::assertSame((string)$card->UID . '.vcf', $uri);
			});

		$this->manager->method('search')->willReturn([
			['isLocalSystemBook' => true, 'CLOUD' => [$cloudId]],
			['CLOUD' => array_map(static fn (string $id): array => ['value' => $id, 'X-OCM' => '1'], $otherIds)],
		]);
		$this->manager->method('getUserAddressBooks')->willReturn([$contactsBook]);

		$result = $this->service->createContact($user, 'cloud.example', 'mahdi@example.org', 'Mahdi', 'mahdi');

		$this->assertNotNull($card);
		$this->assertNotNull($result);
		$this->assertSame((string)$card->UID, $result['UID']);
		$this->assertSame([$cloudId], $result['CLOUD']);
		$this->assertSame(['mahdi@example.org'], $result['EMAIL']);
		$this->assertSame('Mahdi', (string)$card->FN);
		$this->assertSame('mahdi@example.org', (string)$card->EMAIL);
		$this->assertCount(1, $card->select('CLOUD'));
		$this->assertSame($cloudId, (string)$card->CLOUD);
		$this->assertSame('1', (string)$card->CLOUD['X-OCM']);
		$this->assertFalse(isset($card->EMAIL['X-OCM']));
	}

	/**
	 * @testWith ["source.example/team@other.example"]
	 *           ["http://source.example"]
	 */
	public function testLegacyProviderIsNotMarked(string $provider): void {
		$this->ocmReader = $this->ocmWrites = true;
		$contacts = [];
		$this->storeContactsIn($contacts);

		$result = $this->service->createContact('alice', $provider, 'alice@example.org', 'Alice', 'mahdi');

		$this->assertNotNull($result);
		$this->assertSame(['alice@' . $provider], $result['CLOUD']);
		$this->assertSame([['CLOUD' => [['type' => '', 'value' => 'alice@' . $provider]]]], $contacts);
	}

	public function testRepeatedInviteCanRecreateDeletedContact(): void {
		$contacts = [];
		$this->storeContactsIn($contacts);
		$create = fn () => $this->service->createContact('Bob', 'cloud.example', 'bob@example.org', 'Bob', 'mahdi');

		$first = $create();
		$this->assertNotNull($first);
		$this->assertCount(1, $contacts);
		try {
			$create();
			$this->fail('A repeated invite should find the existing card');
		} catch (ContactAlreadyExistsException) {
			$contacts = [];
		}

		$second = $create();
		$this->assertNotNull($second);
		$this->assertCount(1, $contacts);
		$this->assertNotSame($first['UID'], $second['UID']);
	}

	/**
	 * @param list<array> $contacts filled with every stored card, as a typed search returns it
	 */
	private function storeContactsIn(array &$contacts): void {
		$book = $this->createMock(ICreateContactFromString::class);
		$book->method('getUri')->willReturn('contacts');
		$book->method('getPermissions')->willReturn(Constants::PERMISSION_CREATE);
		$book->method('createFromString')
			->willReturnCallback(static function (string $uri, string $data) use (&$contacts): void {
				$cloud = Reader::read($data)->CLOUD;
				$contacts[] = ['CLOUD' => [
					['type' => '', 'value' => (string)$cloud] + (isset($cloud['X-OCM']) ? ['X-OCM' => (string)$cloud['X-OCM']] : []),
				]];
			});
		$this->manager->method('getUserAddressBooks')->willReturn([$book]);
		$this->manager->method('search')->willReturnCallback(static function (string $pattern, array $properties, array $options) use (&$contacts): array {
			return ($options['types'] ?? false)
				? $contacts
				: array_map(static fn (array $contact): array => ['CLOUD' => array_column($contact['CLOUD'], 'value')], $contacts);
		});
	}

	/**
	 * @testWith [true]
	 *           [false]
	 */
	public function testSameAddressWithDifferentTargetsIsStoredOncePerTarget(bool $authorityFirst): void {
		$this->ocmReader = $this->ocmWrites = true;
		$contacts = [];
		$this->storeContactsIn($contacts);
		$create = fn (bool $authorityOnly): ?array => $this->service->createContact(
			$authorityOnly ? 'alice@source.example/team' : 'alice',
			$authorityOnly ? 'other.example' : 'source.example/team@other.example',
			'alice@example.org', 'Alice', 'mahdi',
		);

		$this->assertNotNull($create($authorityFirst));
		$this->assertNotNull($create(!$authorityFirst));
		foreach ([true, false] as $authorityOnly) {
			try {
				$create($authorityOnly);
				$this->fail('A repeated invite should find the existing card');
			} catch (ContactAlreadyExistsException) {
			}
		}

		$marks = array_map(static fn (array $contact): ?string => $contact['CLOUD'][0]['X-OCM'] ?? null, $contacts);
		$this->assertSame($authorityFirst ? ['1', null] : [null, '1'], $marks);
	}

	/**
	 * @testWith [false, false]
	 *           [false, true]
	 *           [true, false]
	 */
	public function testOnlyLegacyCompatibleAddressesAreStoredWithoutReadiness(bool $reader, bool $writes): void {
		$this->ocmReader = $reader;
		$this->ocmWrites = $writes;
		$contacts = [];
		$this->storeContactsIn($contacts);

		$compatible = $this->service->createContact('bob@idp.example', 'cloud.example:8443', 'bob@example.org', 'Bob', 'mahdi');
		$incompatible = $this->service->createContact('bob@https://issuer/Realm', 'cloud.example', 'bob@example.org', 'Bob', 'mahdi');

		$this->assertNotNull($compatible);
		$this->assertNull($incompatible);
		$this->assertSame([['CLOUD' => [['type' => '', 'value' => 'bob@idp.example@cloud.example:8443']]]], $contacts);
	}

	public static function invalidInvites(): array {
		return [
			'provider with userinfo' => ['bob', 'alice@cloud.example'],
			'opaque user at subfolder' => ['a@issuer.example/realm', 'cloud.example/sub'],
			'too long' => [str_repeat('a', 242), 'cloud.example'],
			'bad host' => ['bob', 'cloud_1'],
			'bad port' => ['bob', 'cloud.example:65536'],
			'bad IPv6' => ['bob', '[cloud.example]'],
			'control' => ['bob', "cloud.example/sub\n"],
			'invalid UTF-8' => ["bob\xff", 'cloud.example'],
		];
	}

	/** @dataProvider invalidInvites */
	public function testRejectsUnrepresentableInvite(string $user, string $provider): void {
		$this->ocmReader = $this->ocmWrites = true;
		$contacts = [];
		$this->storeContactsIn($contacts);

		$result = $this->service->createContact($user, $provider, 'bob@example.org', 'Bob', 'mahdi');

		$this->assertNull($result);
		$this->assertSame([], $contacts);
	}

	/**
	 * @testWith ["alice@source.example/team", "other.example"]
	 *           ["alice", "source.example/team@other.example"]
	 */
	public function testUnknownMarkerCannotProveDuplicate(string $user, string $provider): void {
		$this->manager->method('search')->willReturn([['CLOUD' => ['alice@source.example/team@other.example']]]);
		$this->manager->expects($this->never())->method('getUserAddressBooks');

		$this->assertNull($this->service->createContact($user, $provider, 'alice@example.org', 'Alice', 'mahdi'));
	}

	/**
	 * @testWith ["bob@http://cloud.example", "", "cloud.example"]
	 *           ["bob@https://cloud.example", "1", "cloud.example"]
	 *           ["bob@http://cloud.example:443", "", "http://cloud.example"]
	 *           ["bob@cloud.example:443/Team", "", "cloud.example/team"]
	 */
	public function testDistinctProvidersDoNotMatch(string $address, string $marker, string $provider): void {
		$this->ocmReader = $this->ocmWrites = true;
		$contacts = [['CLOUD' => [['value' => $address, 'X-OCM' => $marker]]]];
		$this->storeContactsIn($contacts);

		$this->assertNotNull($this->service->createContact('bob', $provider, 'bob@example.org', 'Bob', 'mahdi'));
	}

}
