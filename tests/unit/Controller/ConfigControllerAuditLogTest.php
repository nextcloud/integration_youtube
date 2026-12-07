<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\IntegrationYoutube\Tests\Unit\Controller;

use OCA\IntegrationYoutube\AppInfo\Application;
use OCA\IntegrationYoutube\AuditLog\AuditLogger;
use OCA\IntegrationYoutube\AuditLog\Operation;
use OCA\IntegrationYoutube\Controller\ConfigController;
use OCP\AppFramework\Services\IAppConfig;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IL10N;
use OCP\IRequest;
use OCP\Security\ICrypto;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Drives ConfigController with the requests the settings pages send and checks
 * every entry it writes to the audit log.
 */
class ConfigControllerAuditLogTest extends TestCase {
	private const API_KEY = 'the-youtube-api-key';

	/** @var array<string, array{string, bool}> value and whether it is stored lazily */
	private array $appValues = [];
	/** @var list<array{Operation, string, array<string, mixed>, string, array<string, array{string, bool}>}> operation, message, parameters, the message as admin_audit writes it, the app values at that moment */
	private array $entries = [];

	private function createController(): ConfigController {
		$appConfig = $this->createMock(IAppConfig::class);
		// like on the server before lazy values are loaded, a read without lazy: true gets the default for a value stored lazily (a lazy read sees both)
		$appConfig->method('getAppValueString')->willReturnCallback(function ($k, $d = '', $lazy = false): string {
			[$value, $storedLazy] = $this->appValues[$k] ?? [$d, $lazy];
			return !$storedLazy || $lazy ? $value : $d;
		});
		$appConfig->method('setAppValueString')->willReturnCallback(function ($k, $v, $lazy = false, $sensitive = false): bool {
			$this->appValues[$k] = [$v, $lazy];
			return true;
		});

		// ICrypto::encrypt() uses a random IV, so the same value never encrypts to the same string twice
		$crypto = $this->createMock(ICrypto::class);
		$crypto->method('encrypt')->willReturnCallback(fn (string $v) => 'enc:' . bin2hex(random_bytes(4)) . ':' . base64_encode($v));
		$crypto->method('decrypt')->willReturnCallback(function (string $v): string {
			if (!str_starts_with($v, 'enc:')) {
				throw new \Exception('HMAC does not match.');
			}
			return base64_decode(explode(':', $v, 3)[2]);
		});

		$auditLogger = $this->createMock(AuditLogger::class);
		$auditLogger->method('log')->willReturnCallback(function (Operation $operation, string $message, array $parameters = []): void {
			// the real AuditLogger formats the message, and admin_audit runs vsprintf() on it with the parameters
			$events = [];
			$dispatcher = $this->createMock(IEventDispatcher::class);
			$dispatcher->method('dispatchTyped')->willReturnCallback(function (Event $event) use (&$events): void {
				$events[] = $event;
			});
			(new AuditLogger($dispatcher))->log($operation, $message, $parameters);
			$written = vsprintf($events[0]->getLogMessage(), array_values($events[0]->getParameters()));
			$this->entries[] = [$operation, $message, $parameters, $written, $this->appValues];
		});

		return new ConfigController(
			Application::APP_ID,
			$this->createMock(IRequest::class),
			$appConfig,
			$this->createMock(IL10N::class),
			$this->createMock(LoggerInterface::class),
			$crypto,
			$auditLogger,
			'admin',
		);
	}

	/** @return list<array{Operation, array<string, mixed>}> */
	private function operationsAndParameters(): array {
		return array_map(static fn (array $entry) => [$entry[0], $entry[2]], $this->entries);
	}

	private function storeApiKey(string $value): void {
		$this->appValues['token'] = ['enc:0:' . base64_encode($value), true];
	}

	public function testApiKeyWritesOneEntryWithoutTheKey(): void {
		// AdminSettings.vue onSensitiveInput()
		$this->createController()->setAdminConfigWithPasswordConfirm(['token' => self::API_KEY]);

		$this->assertSame([[Operation::AdminConfigUpdated, ['config_key' => 'token']]], $this->operationsAndParameters());
		$this->assertSame('YouTube admin setting token was changed', $this->entries[0][3]);
		// written after the new key is stored
		$this->assertStringEndsWith(':' . base64_encode(self::API_KEY), $this->entries[0][4]['token'][0] ?? '');
		$this->assertTrue($this->entries[0][4]['token'][1]);
	}

	public function testTheSameApiKeyTypedAgainWritesNoEntry(): void {
		$this->storeApiKey(self::API_KEY);

		$this->createController()->setAdminConfigWithPasswordConfirm(['token' => self::API_KEY]);

		$this->assertSame([], $this->entries);
	}

	public function testAnEmptyKeyThatWasNeverStoredWritesNoEntry(): void {
		$this->createController()->setAdminConfigWithPasswordConfirm(['token' => '']);

		$this->assertSame([], $this->entries);
	}

	public function testClearingTheApiKeyWritesOneEntry(): void {
		$this->storeApiKey(self::API_KEY);

		$this->createController()->setAdminConfigWithPasswordConfirm(['token' => '']);

		$this->assertSame([[Operation::AdminConfigUpdated, ['config_key' => 'token']]], $this->operationsAndParameters());
		$this->assertSame('', $this->appValues['token'][0]);
	}

	public function testAnApiKeyThatCannotBeDecryptedCountsAsEmpty(): void {
		$this->appValues['token'] = ['not-a-ciphertext', true];

		$this->createController()->setAdminConfigWithPasswordConfirm(['token' => '']);
		$this->appValues['token'] = ['not-a-ciphertext', true];
		$this->createController()->setAdminConfigWithPasswordConfirm(['token' => self::API_KEY]);

		$this->assertSame([[Operation::AdminConfigUpdated, ['config_key' => 'token']]], $this->operationsAndParameters());
		$this->assertStringStartsWith('enc:', $this->appValues['token'][0]);
	}

	public function testOtherEndpointsWriteNoEntry(): void {
		// the admin page sends the key only to the endpoint with password confirmation
		$this->createController()->setAdminConfig(['token' => self::API_KEY]);
		$this->createController()->setAdminConfigWithPasswordConfirm(['search_enabled' => '1']);
		// PersonalSettings.vue saveOptions()
		$this->createController()->setUserConfig(['search_enabled' => '1']);

		$this->assertSame([], $this->entries);
	}

	public function testNoApiKeyReachesTheAuditLog(): void {
		$this->createController()->setAdminConfigWithPasswordConfirm(['token' => self::API_KEY]);
		$this->createController()->setAdminConfigWithPasswordConfirm(['token' => 'another-api-key']);

		$this->assertCount(2, $this->entries);
		$written = json_encode(array_map(static fn (array $e) => [$e[2], $e[3]], $this->entries), JSON_UNESCAPED_SLASHES);
		foreach ([self::API_KEY, 'another-api-key'] as $secret) {
			$this->assertStringNotContainsString($secret, $written);
		}
	}
}
