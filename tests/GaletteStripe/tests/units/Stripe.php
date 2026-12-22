<?php

/**
 * This file is part of Galette Stripe plugin (https://galette-plugins.github.io/plugin-stripe).
 * SPDX-FileCopyrightText: Copyright © 2021-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GaletteStripe\tests\units;

use Analog\Analog;
use Galette\Core\PluginInstall;
use Galette\Core\Preferences;
use Galette\Core\Preferences\Storage;
use Galette\Core\SecretBox;
use Galette\Tests\GaletteTestCase;
use GaletteStripe\Updates\UpgradeTo11;

use function Safe\unlink;

/**
 * Stripe tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 * @author Guillaume AGNIERAY <dev@agnieray.net>
 */
class Stripe extends GaletteTestCase
{
    protected int $seed = 20250617153548;
    protected bool $load_plugins = true;

    /**
     * Cleanup after each test method
     */
    public function tearDown(): void
    {
        $delete = $this->zdb->delete(STRIPE_PREFIX . \GaletteStripe\Stripe::TABLE);
        $this->zdb->execute($delete);
        parent::tearDown();
    }

    /**
     * Test empty
     */
    public function testEmpty(): void
    {
        $stripe = new \GaletteStripe\Stripe($this->zdb, $this->preferences);
        $this->assertSame('', $stripe->getPubKey());
        $this->assertSame('', $stripe->getPrivKey());
        $this->assertSame('', $stripe->getWebhookSecret());
        $this->assertSame('FR', $stripe->getCountry());
        $this->assertSame('eur', $stripe->getCurrency());

        $amounts = $stripe->getAmounts($this->login);
        $this->assertCount(0, $amounts);
        $this->assertCount(7, $stripe->getAllAmounts());
        $this->assertTrue($stripe->areAmountsLoaded());
        $this->assertTrue($stripe->isLoaded());
    }

    /**
     * Read a core preference as it is stored
     *
     * @param string $name Preference name
     */
    private function getStoredPref(string $name): string
    {
        $select = $this->zdb->select(Preferences::TABLE);
        $select->where(['nom_pref' => $name]);
        return $this->zdb->execute($select)->current()->val_pref;
    }

    /**
     * Store a core preference as it is, then load preferences
     *
     * @param string $name  Preference name
     * @param string $value Stored value
     */
    private function setStoredPref(string $name, string $value): void
    {
        $update = $this->zdb->update(Preferences::TABLE);
        $update->set(['val_pref' => $value])->where(['nom_pref' => $name]);
        $this->zdb->execute($update);
        $this->preferences->load();
    }

    /**
     * Encrypt a value with another key than the one in use
     *
     * @param string $value   Value
     * @param string $context Encryption context
     */
    private function sealWithAnotherKey(string $value, string $context): string
    {
        $key_file = GALETTE_TEMPIMAGES_PATH . 'another-encryption.key';
        try {
            return (new SecretBox($key_file))->seal($value, $context);
        } finally {
            unlink($key_file);
        }
    }

    /**
     * Run something while there is no encryption key, and none can be created
     *
     * @param callable $callback What to run
     */
    private function withoutKey(callable $callback): void
    {
        $class = new \ReflectionClass(SecretBox::class);
        $previous = $class->getStaticPropertyValue('instances');
        $missing = new SecretBox(GALETTE_CONFIG_PATH . 'missing-directory/encryption.key');
        $class->setStaticPropertyValue('instances', [GALETTE_CONFIG_PATH . SecretBox::KEY_FILE => $missing]);
        try {
            $callback();
        } finally {
            $class->setStaticPropertyValue('instances', $previous);
        }
    }

    /**
     * Read a plugin setting as it is stored
     *
     * @param string $name Setting name
     *
     * @return ?string null if it does not exist
     */
    private function getStoredSetting(string $name): ?string
    {
        $select = $this->zdb->select(STRIPE_PREFIX . \GaletteStripe\Stripe::TABLE);
        $select->where(['nom_pref' => $name]);
        return $this->zdb->execute($select)->current()->val_pref ?? null;
    }

    /**
     * Add a setting the way previous versions did
     *
     * @param string $name  Setting name
     * @param string $value Value
     */
    private function addLegacySetting(string $name, string $value): void
    {
        $insert = $this->zdb->insert(STRIPE_PREFIX . \GaletteStripe\Stripe::TABLE);
        $insert->values(['nom_pref' => $name, 'val_pref' => $value]);
        $this->zdb->execute($insert);
    }

    /**
     * Run the upgrade to 1.1
     */
    private function runUpgrade(): void
    {
        require_once __DIR__ . '/../../../../scripts/upgrade-to-1.1.php';
        (new UpgradeTo11())->run($this->zdb, new PluginInstall());
        $this->preferences->load();
    }

    /**
     * Secrets are stored encrypted, and read back
     */
    public function testSecretsAreEncrypted(): void
    {
        $this->logSuperAdmin();
        $stripe = new \GaletteStripe\Stripe($this->zdb, $this->preferences);
        $stripe->setPrivKey('sk_test_secret');
        $stripe->setWebhookSecret('whsec_secret');
        $this->assertTrue($stripe->store($this->login));

        foreach ([\GaletteStripe\Stripe::PREF_PRIVKEY, \GaletteStripe\Stripe::PREF_WEBHOOK_SECRET] as $name) {
            $this->assertTrue(SecretBox::isSealed($this->getStoredPref($name)));
        }

        $this->preferences->load();
        $stripe = new \GaletteStripe\Stripe($this->zdb, $this->preferences);
        $this->assertSame('sk_test_secret', $stripe->getPrivKey());
        $this->assertSame('whsec_secret', $stripe->getWebhookSecret());
    }

    /**
     * Saving other settings keeps a secret that cannot be decrypted: its key may be restored
     */
    public function testUnreadableSecretIsKept(): void
    {
        $name = \GaletteStripe\Stripe::PREF_PRIVKEY;
        $stored = $this->sealWithAnotherKey('sk_test_secret', Storage::encryptionContext($name));
        $this->setStoredPref($name, $stored);
        $this->expectLogEntry(Analog::ERROR, 'cannot be decrypted');

        $this->logSuperAdmin();
        $stripe = new \GaletteStripe\Stripe($this->zdb, $this->preferences);
        $this->assertSame('', $stripe->getPrivKey());
        $stripe->setCountry('BE');
        $this->assertTrue($stripe->store($this->login));
        $this->assertSame($stored, $this->getStoredPref($name));
    }

    /**
     * Without an encryption key, secrets are refused: they are never stored in clear
     */
    public function testSecretsWithoutKey(): void
    {
        $this->logSuperAdmin();
        $this->withoutKey(function (): void {
            $preferences = new Preferences($this->zdb);
            $stripe = new \GaletteStripe\Stripe($this->zdb, $preferences);
            $stripe->setPrivKey('sk_test_secret');
            $this->assertFalse($stripe->store($this->login));
            $this->assertStringContainsString('cannot be stored', implode(' ', $preferences->getErrors()));
        });
        $this->assertSame('', $this->getStoredPref(\GaletteStripe\Stripe::PREF_PRIVKEY));
    }

    /**
     * Secrets stored in clear by previous versions are encrypted on upgrade
     */
    public function testUpgrade(): void
    {
        $this->addLegacySetting('stripe_privkey', 'sk_test_secret');
        $this->addLegacySetting('stripe_webhook_secret', '');

        $this->runUpgrade();

        $this->assertTrue(SecretBox::isSealed($this->getStoredPref(\GaletteStripe\Stripe::PREF_PRIVKEY)));
        $this->assertNull($this->getStoredSetting('stripe_privkey'));
        $this->assertNull($this->getStoredSetting('stripe_webhook_secret'));

        $stripe = new \GaletteStripe\Stripe($this->zdb, $this->preferences);
        $this->assertSame('sk_test_secret', $stripe->getPrivKey());
        $this->assertSame('', $stripe->getWebhookSecret());
    }

    /**
     * On upgrade, preferences do not exist yet
     */
    public function testUpgradeAddsPreference(): void
    {
        $delete = $this->zdb->delete(Preferences::TABLE);
        $delete->where(['nom_pref' => \GaletteStripe\Stripe::PREF_PRIVKEY]);
        $this->zdb->execute($delete);
        $this->addLegacySetting('stripe_privkey', 'sk_test_secret');

        $this->runUpgrade();

        $this->assertTrue(SecretBox::isSealed($this->getStoredPref(\GaletteStripe\Stripe::PREF_PRIVKEY)));
        $stripe = new \GaletteStripe\Stripe($this->zdb, $this->preferences);
        $this->assertSame('sk_test_secret', $stripe->getPrivKey());
    }

    /**
     * Without an encryption key, upgrade fails and nothing is lost: it can be run again
     */
    public function testUpgradeWithoutKey(): void
    {
        $this->addLegacySetting('stripe_privkey', 'sk_test_secret');
        $this->withoutKey(function (): void {
            try {
                $this->runUpgrade();
                $this->fail('Upgrade should have failed');
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('encryption key', $e->getMessage());
            }
        });
        $this->assertSame('sk_test_secret', $this->getStoredSetting('stripe_privkey'));
        $this->assertSame('', $this->getStoredPref(\GaletteStripe\Stripe::PREF_PRIVKEY));
    }
}
