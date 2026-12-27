<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2020 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Contacts\Service;

use Exception;
use InvalidArgumentException;
use OCA\Contacts\AppInfo\Application;
use OCA\Contacts\Exception\ContactAlreadyExistsException;
use OCA\Contacts\Service\Social\CompositeSocialProvider;
use OCA\DAV\CardDAV\CardDavBackend;
use OCA\DAV\CardDAV\ContactsManager;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Constants;
use OCP\Contacts\IManager;
use OCP\Federation\ICloudIdManager;
use OCP\Http\Client\IClientService;
use OCP\IAddressBook;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\ICreateContactFromString;
use OCP\IURLGenerator;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Sabre\VObject\Component\VCard;
use Sabre\VObject\UUIDUtil;
use function in_array;

class SocialApiService {

	private const CARDDAV_INDEX_BYTES = 254;
	private const CLOUD_OCM = 'X-OCM';

	protected const ALLOWED_CONTENT_TYPES = [
		'image/png',
		'image/jpeg',
		'image/gif'
	];
	private string $appName;

	public function __construct(
		private CompositeSocialProvider $socialProvider,
		private ContainerInterface $serverContainer,
		private IManager $manager,
		private IConfig $config,
		private IClientService $clientService,
		private IURLGenerator $urlGen,
		private ITimeFactory $timeFactory,
		private ImageResizer $imageResizer,
		private LoggerInterface $logger,
		private IAppConfig $appConfig,
		private ICloudIdManager $cloudIdManager,
	) {
		$this->appName = Application::APP_ID;
	}

	/**
	 * Allow users to retrieve avatars from social networks (default: yes)
	 */
	public function syncAllowedByAdmin() : bool {
		$syncAllowedByAdmin = $this->config->getAppValue($this->appName, 'allowSocialSync', 'yes');
		return $syncAllowedByAdmin === 'yes';
	}

	/**
	 * Automated background syncs for social avatars (default: no)
	 */
	public function backgroundSyncEnabled(string $userId) : bool {
		$backgroundSyncEnabledByUser = $this->config->getUserValue($userId, $this->appName, 'enableSocialSync', 'no');
		return $this->syncAllowedByAdmin() && ($backgroundSyncEnabledByUser === 'yes');
	}

	/**
	 * returns an array of supported social networks
	 *
	 * @return array array of the supported social networks
	 */
	public function getSupportedNetworks() : array {
		if (!$this->syncAllowedByAdmin()) {
			return [];
		}
		return $this->socialProvider->getSupportedNetworks();
	}

	/**
	 * Adds/updates photo for contact
	 *
	 * @param array $contact reference to the contact to update
	 * @param string $imageType the image type of the photo
	 * @param string $photo the photo as base64 string
	 */
	protected function addPhoto(array &$contact, string $imageType, string $photo) {
		$version = $contact['VERSION'];

		if (!empty($contact['PHOTO'])) {
			// overwriting without notice!
		}

		if ($version >= 4.0) {
			// overwrite photo
			$contact['PHOTO'] = 'data:' . $imageType . ';base64,' . $photo;
		} elseif ($version >= 3.0) {
			// add new photo
			$imageType = str_replace('image/', '', $imageType);
			$contact['PHOTO;ENCODING=b;TYPE=' . $imageType . ';VALUE=BINARY'] = $photo;

			// remove previous photo (necessary as new attribute is not equal to 'PHOTO')
			unset($contact['PHOTO']);
		}
	}

	/**
	 * Gets the address book of an addressBookId
	 *
	 * @param string $addressbookId the identifier of the addressbook
	 * @param IManager|null $manager optional a ContactManager to use
	 *
	 * @return IAddressBook|null the corresponding addressbook or null
	 */
	protected function getAddressBook(string $addressbookId, ?IManager $manager = null) : ?IAddressBook {
		$addressBook = null;
		if ($manager === null) {
			$manager = $this->manager;
		}
		$addressBooks = $manager->getUserAddressBooks();
		foreach ($addressBooks as $ab) {
			if ($ab->getUri() === $addressbookId) {
				$addressBook = $ab;
			}
		}

		$addressBookIsUpdatable = $addressBook !== null
			&& ($addressBook->getPermissions() & Constants::PERMISSION_UPDATE);

		if (!$addressBookIsUpdatable) {
			return null;
		}

		return $addressBook;
	}

	/**
	 * Retrieves and initiates all address books from a user
	 *
	 * @param string $userId the user to query
	 * @param IManager $manager the contact manager to load
	 */
	protected function registerAddressBooks($userId, IManager $manager) {
		$coma = $this->serverContainer->get(ContactsManager::class);
		$coma->setupContactsProvider($manager, $userId, $this->urlGen);
		$this->manager = $manager;
	}

	/**
	 * Retrieves social profile data for a contact and updates the entry
	 *
	 * @param string $addressBookId the address book identifier
	 * @param string $contactId the contact identifier
	 * @param string|null $network the social network to use (if unknown: take first match)
	 *
	 * @return JSONResponse an empty JSONResponse with respective http status code
	 */
	public function updateContact(string $addressBookId, string $contactId, ?string $network) : JSONResponse {
		if (!$this->syncAllowedByAdmin()) {
			return new JSONResponse([], Http::STATUS_FORBIDDEN);
		}

		$socialData = null;
		$imageType = null;
		$urls = [];
		$allConnectors = $this->socialProvider->getSocialConnectors();

		try {
			// get corresponding address book
			$addressBook = $this->getAddressBook(urldecode($addressBookId));
			if (is_null($addressBook)) {
				return new JSONResponse([], Http::STATUS_BAD_REQUEST);
			}

			// search contact in that address book, get social data
			$contacts = $addressBook->search($contactId, ['UID'], ['types' => true]);

			if (!isset($contacts[0])) {
				return new JSONResponse([], Http::STATUS_PRECONDITION_FAILED);
			}

			$contact = $contacts[0];

			if ($network) {
				$connector = $this->socialProvider->getSocialConnector($network);
				if ($connector === null) {
					return new JSONResponse([], Http::STATUS_BAD_REQUEST);
				}
				$allConnectors = [$connector];
			}

			$connectors = array_filter($allConnectors, function ($connector) use ($contact) {
				return $connector->supportsContact($contact);
			});

			if (count($connectors) == 0) {
				return new JSONResponse([], Http::STATUS_PRECONDITION_FAILED);
			}

			foreach ($connectors as $connector) {
				$urls = array_filter(array_merge($urls, $connector->getImageUrls($contact)), function ($url) {
					return filter_var($url, FILTER_VALIDATE_URL) !== false;
				});
			}

			if (count($urls) == 0) {
				return new JSONResponse([], Http::STATUS_BAD_REQUEST);
			}

			foreach ($urls as $url) {
				try {
					$httpResult = $this->clientService->newClient()->get($url);
					$socialData = $httpResult->getBody();
					$imageType = $httpResult->getHeader('content-type');
					if (isset($socialData) && !empty($imageType)) {
						break;
					}
				} catch (\Exception $e) {
				}
			}

			if (!$socialData || $imageType === null) {
				return new JSONResponse([], Http::STATUS_NOT_FOUND);
			}
			if (!in_array($imageType, self::ALLOWED_CONTENT_TYPES)) {
				return new JSONResponse([], Http::STATUS_UNSUPPORTED_MEDIA_TYPE);
			}

			if (is_resource($socialData)) {
				$socialData = stream_get_contents($socialData);
			}

			$socialData = $this->imageResizer->resizeImage($socialData);

			if (!$socialData) {
				return new JSONResponse([], Http::STATUS_INTERNAL_SERVER_ERROR);
			}

			// update contact
			$changes = [];
			$changes['URI'] = $contact['URI'];
			$changes['VERSION'] = $contact['VERSION'];

			$this->addPhoto($changes, $imageType, base64_encode($socialData));

			if (isset($changes['PHOTO'], $contact['PHOTO']) && $changes['PHOTO'] === $contact['PHOTO']) {
				return new JSONResponse([], Http::STATUS_NOT_MODIFIED);
			}

			$addressBook->createOrUpdate($changes);
		} catch (\Exception $e) {
			return new JSONResponse([], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
		return new JSONResponse([], Http::STATUS_OK);
	}

	public static function contactProvider(string $provider): ?string {
		if (!mb_check_encoding($provider, 'UTF-8') || preg_match('/[\x00-\x1f\x7f]/', $provider)
			|| !preg_match('~^(?:(https?)://)?([^/?#@\s]+)(/[^?#\s]*)?$~iD', $provider, $parts)) {
			return null;
		}
		$http = strtolower($parts[1]) === 'http';
		$authority = self::normalizeAuthority($parts[2], $http ? 80 : 443);
		if ($authority === null) {
			return null;
		}
		return ($http ? 'http://' : '') . $authority . rtrim($parts[3] ?? '', '/');
	}

	/**
	 * Creates a contact from an accepted OCM invitation.
	 *
	 * @return array{UID: string, URI: string, ADDRESSBOOK_URI: string, FN: string, EMAIL: list<string>, CLOUD: list<string>}|null
	 * @throws ContactAlreadyExistsException
	 */
	public function createContact(string $remoteUser, string $provider, string $email, string $name, string $userId): ?array {
		$provider = self::contactProvider($provider);
		if ($remoteUser === '' || $provider === null) {
			return null;
		}
		$cloudId = $remoteUser . '@' . $provider;
		if (!$this->isValidAddress($cloudId)) {
			return null;
		}

		try {
			$this->registerAddressBooks($userId, $this->manager);

			$target = [$remoteUser, $provider];
			if ($this->hasCloudId($cloudId, $target)) {
				$this->logger->info('Contact with cloud id ' . $cloudId . ' already exists.', ['app' => Application::APP_ID]);
				throw new ContactAlreadyExistsException('Contact with cloud id ' . $cloudId . ' already exists.');
			}

			$marked = !str_contains($provider, '/') && $this->canWriteOcmAddresses();
			if (!$marked && $target !== $this->legacyTarget($cloudId)) {
				$this->logger->error('Contact with cloud id {cloudId} needs OCM address support from the server.', ['app' => Application::APP_ID, 'cloudId' => $cloudId]);
				return null;
			}

			$addressBook = $this->pickAddressBookForContactCreation($this->manager->getUserAddressBooks());
			if (!isset($addressBook)) {
				$this->logger->error('No suitable address book found. Unable to add the new contact on invite accepted.', ['app' => Application::APP_ID]);
				return null;
			}

			// createOrUpdate only preserves TYPE, so the OCM parameter needs a serialized vCard.
			$uid = UUIDUtil::getUUID();
			$uri = $uid . '.vcf';
			$card = new VCard(['UID' => $uid, 'FN' => $name, 'EMAIL' => $email]);
			$card->add('CLOUD', $cloudId, $marked ? [self::CLOUD_OCM => '1'] : []);
			$addressBook->createFromString($uri, $card->serialize());
			return [
				'UID' => $uid,
				'URI' => $uri,
				'ADDRESSBOOK_URI' => $addressBook->getUri(),
				'FN' => $name,
				'EMAIL' => [$email],
				'CLOUD' => [$cloudId],
			];
		} catch (ContactAlreadyExistsException $e) {
			throw $e;
		} catch (Exception $e) {
			$this->logger->error('An exception occurred creating a new contact', ['app' => Application::APP_ID, 'exception' => $e]);
		}
		return null;
	}

	protected function canReadOcmAddresses(): bool {
		$capability = IManager::class . '::CLOUD_OCM';
		return defined($capability) && constant($capability) === self::CLOUD_OCM;
	}

	private function canWriteOcmAddresses(): bool {
		return $this->canReadOcmAddresses() && $this->appConfig->getValueBool('core', 'ocm_identity_writes');
	}

	/** @param array{string, string} $target */
	private function hasCloudId(string $cloudId, array $target): bool {
		$prefix = mb_strcut($cloudId, 0, self::CARDDAV_INDEX_BYTES);
		$options = ['escape_like_param' => false, 'enumeration' => false, 'fullmatch' => false];
		if ($this->canReadOcmAddresses()) {
			$options['types'] = true;
		}
		$contacts = $this->manager->search($prefix, ['CLOUD'], ['strict_search' => true] + $options);
		if ($this->containsTarget($contacts, $target)) {
			return true;
		}

		// Case-sensitive indexes can miss a differently cased host or an outer scheme.
		$userPrefix = $target[0] . '@';
		if (strlen($userPrefix) >= strlen($prefix)) {
			return false;
		}
		$pattern = addcslashes($userPrefix, '\\_%') . '%';
		return $this->containsTarget($this->manager->search($pattern, ['CLOUD'], $options), $target);
	}

	/**
	 * @param list<array{isLocalSystemBook?: bool, CLOUD?: mixed}> $contacts
	 * @param array{string, string} $target
	 */
	private function containsTarget(array $contacts, array $target): bool {
		$canReadOcmAddresses = $this->canReadOcmAddresses();
		foreach ($contacts as $contact) {
			if (!empty($contact['isLocalSystemBook'])) {
				continue;
			}
			$values = $contact['CLOUD'] ?? [];
			if (!is_array($values) || array_key_exists('value', $values)) {
				$values = [$values];
			}
			foreach ($values as $entry) {
				$value = is_array($entry) ? ($entry['value'] ?? null) : $entry;
				if (!is_string($value)) {
					continue;
				}
				$marked = is_array($entry) && ($entry[self::CLOUD_OCM] ?? null) === '1';
				$stored = $marked ? $this->ocmTarget($value) : $this->legacyTarget($value);
				if ($stored !== $target) {
					continue;
				}
				if (!$canReadOcmAddresses) {
					$ocm = $this->ocmTarget($value);
					if ($ocm !== null && $ocm !== $target) {
						throw new InvalidArgumentException('Cannot determine the OCM marker for an ambiguous contact.');
					}
				}
				return true;
			}
		}
		return false;
	}

	/** @return array{string, string}|null */
	private function ocmTarget(string $cloudId): ?array {
		$separator = strrpos($cloudId, '@');
		if ($separator === false || $separator === 0 || !$this->isValidAddress($cloudId)) {
			return null;
		}
		$authority = self::normalizeAuthority(substr($cloudId, $separator + 1));
		return $authority === null ? null : [substr($cloudId, 0, $separator), $authority];
	}

	/** @return array{string, string}|null */
	private function legacyTarget(string $cloudId): ?array {
		try {
			$resolved = $this->cloudIdManager->resolveCloudId($cloudId);
		} catch (InvalidArgumentException) {
			return null;
		}
		$provider = self::contactProvider($resolved->getRemote());
		return $provider === null ? null : [$resolved->getUser(), $provider];
	}

	private function isValidAddress(string $cloudId): bool {
		return mb_check_encoding($cloudId, 'UTF-8') && mb_strlen($cloudId) <= 255 && !preg_match('/[\x00-\x1f\x7f]/', $cloudId);
	}

	private static function normalizeAuthority(string $authority, int $defaultPort = 443): ?string {
		if (!preg_match('/^(?:\[([0-9a-f:.]+)\]|([^:]+))(?::([0-9]{1,5}))?$/iD', $authority, $parts)) {
			return null;
		}
		$port = (int)($parts[3] ?? $defaultPort);
		$valid = $parts[1] !== ''
			? filter_var($parts[1], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false
			: filter_var($parts[2], FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false;
		if (!$valid || $port < 1 || $port > 65535) {
			return null;
		}
		$host = $parts[1] !== '' ? '[' . $parts[1] . ']' : $parts[2];
		return strtolower($host) . ($port === $defaultPort ? '' : ':' . $port);
	}

	/**
	 * @param IAddressBook[] $addressBooks
	 */
	private function pickAddressBookForContactCreation(array $addressBooks): ?ICreateContactFromString {
		$fallback = null;
		foreach ($addressBooks as $addressBook) {
			if (!$addressBook instanceof ICreateContactFromString
				|| $addressBook->isSystemAddressBook()
				|| $addressBook->isShared()
				|| ($addressBook->getPermissions() & Constants::PERMISSION_CREATE) === 0) {
				continue;
			}
			if ($addressBook->getUri() === CardDavBackend::PERSONAL_ADDRESSBOOK_URI) {
				return $addressBook;
			}
			$fallback ??= $addressBook;
		}
		return $fallback;
	}

	/**
	 * checks an addressbook is existing
	 *
	 * @param string $searchBookId the UID of the addressbook to verify
	 * @param string $userId the user that should have access
	 *
	 * @return bool true if the addressbook exists
	 */
	public function existsAddressBook(string $searchBookId, string $userId): bool {
		$manager = $this->manager;
		$coma = $this->serverContainer->get(ContactsManager::class);
		$coma->setupContactsProvider($manager, $userId, $this->urlGen);
		return $this->getAddressBook($searchBookId, $manager) !== null;
	}

	/**
	 * checks a contact exists in an address book
	 *
	 * @param string $searchContactId the UID of the contact to verify
	 * @param string $searchBookId the UID of the addressbook to look in
	 * @param string $userId the user that should have access
	 *
	 * @return bool true if the contact exists
	 */
	public function existsContact(string $searchContactId, string $searchBookId, string $userId): bool {
		// load address books for the user
		$manager = $this->manager;
		$coma = $this->serverContainer->get(ContactsManager::class);
		$coma->setupContactsProvider($manager, $userId, $this->urlGen);
		$addressBook = $this->getAddressBook($searchBookId, $manager);
		if ($addressBook == null) {
			return false;
		}

		$check = $addressBook->search($searchContactId, ['UID'], ['types' => true]);
		return !empty($check);
	}

	/**
	 * Stores the result of social avatar updates for each contact
	 * (used during batch updates in updateAddressBooks)
	 *
	 * @param array $report where the results are added
	 * @param string $entry the element to add
	 * @param int $status the (http) status code
	 *
	 * @return array the report including the new entry
	 */
	protected function registerUpdateResult(array $report, string $entry, int $status) : array {
		// initialize report on first call
		if (empty($report)) {
			$report = [
				'updated' => [],
				'checked' => [],
				'failed' => [],
			];
		}
		// add entry to respective sub-array
		switch ($status) {
			case Http::STATUS_OK:
				array_push($report['updated'], $entry);
				break;
			case Http::STATUS_NOT_MODIFIED:
				array_push($report['checked'], $entry);
				break;
			default:
				if (!isset($report['failed'][$status])) {
					$report['failed'][$status] = [];
				}
				array_push($report['failed'][$status], $entry);
		}
		return $report;
	}

	/**
	 * sorts an array of address books
	 *
	 * @param IAddressBook $a
	 * @param IAddressBook $b
	 *
	 * @return int comparison by URI
	 */
	protected function sortAddressBooks(IAddressBook $a, IAddressBook $b) {
		return strcmp($a->getURI(), $b->getURI());
	}

	/**
	 * sorts an array of contacts
	 *
	 * @param array $a
	 * @param array $b
	 *
	 * @return int comparison by UID
	 */
	protected function sortContacts(array $a, array $b) {
		return strcmp($a['UID'], $b['UID']);
	}

	/**
	 * Updates social profile data for all contacts of an address book
	 *
	 * @param string $userId the address book owner
	 * @param string|null $offsetBook the addressbook to resume from
	 * @param string|null $offsetContact the contact to resume from
	 * @param string|null $network the social network to use (take first match if unset)
	 *
	 * @return JSONResponse JSONResponse with the list of changed and failed contacts
	 */
	public function updateAddressBooks(string $userId, ?string $offsetBook = null, ?string $offsetContact = null, ?string $network = null) : JSONResponse {
		if (!$this->backgroundSyncEnabled($userId)) {
			return new JSONResponse([], Http::STATUS_FORBIDDEN);
		}

		$delay = 1;
		$response = [];
		$startTime = $this->timeFactory->getTime();

		// get corresponding address book
		$this->registerAddressBooks($userId, $this->manager);
		$addressBooks = $this->manager->getUserAddressBooks();
		usort($addressBooks, [$this, 'sortAddressBooks']); // make sure the order stays the same in consecutive calls

		foreach ($addressBooks as $addressBook) {
			if ((is_null($addressBook)
				|| ($addressBook->isShared() || $addressBook->isSystemAddressBook()))) {
				// TODO: filter out deactivated books, see https://github.com/nextcloud/server/issues/17537
				continue;
			}

			// in case this is a follow-up, jump to the last stopped address book
			if (!is_null($offsetBook)) {
				if ($addressBook->getURI() !== $offsetBook) {
					continue;
				}
				$offsetBook = null;
			}

			// get contacts in that address book
			/** @noinspection SpellCheckingInspection */
			$contacts = $addressBook->search('', ['X-SOCIALPROFILE'], ['types' => true]);
			usort($contacts, [$this, 'sortContacts']); // make sure the order stays the same in consecutive calls

			// update one contact after another
			foreach ($contacts as $contact) {
				// in case this is a follow-up, jump to the last stopped contact
				if (!is_null($offsetContact)) {
					if ($contact['UID'] !== $offsetContact) {
						continue;
					}
					$offsetContact = null;
				}

				try {
					$r = $this->updateContact($addressBook->getURI(), $contact['UID'], $network);
					$response = $this->registerUpdateResult($response, $contact['FN'], (int)$r->getStatus());
				} catch (\Exception $e) {
					$response = $this->registerUpdateResult($response, $contact['FN'], -1);
				}

				// stop after 15sec (to be continued with next chunk)
				if (($this->timeFactory->getTime() - $startTime) > 15) {
					$response['stoppedAt'] = [
						'addressBook' => $addressBook->getURI(),
						'contact' => $contact['UID'],
					];
					return new JSONResponse([$response], Http::STATUS_PARTIAL_CONTENT);
				}

				// delay to prevent rate limiting issues
				sleep($delay);
			}
		}
		return new JSONResponse([$response], Http::STATUS_OK);
	}
}
