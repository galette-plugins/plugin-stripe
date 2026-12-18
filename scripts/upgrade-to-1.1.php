<?php

/**
 * This file is part of Galette Stripe plugin (https://galette-plugins.github.io/plugin-stripe).
 * SPDX-FileCopyrightText: Copyright © 2021-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GaletteStripe\Updates;

use Galette\Core\Preferences\Storage;
use Galette\Core\SecretBox;
use Galette\Updater\AbstractUpdater;
use GaletteStripe\Stripe;

/**
 * Stripe plugin 1.1 database upgrade: secrets become core preferences, stored encrypted
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class UpgradeTo11 extends AbstractUpdater
{
    /** Core preferences, by name of the setting they replace */
    private const array SECRETS = [
        'stripe_privkey' => Stripe::PREF_PRIVKEY,
        'stripe_webhook_secret' => Stripe::PREF_WEBHOOK_SECRET,
    ];

    protected ?string $db_version = '1.1';

    /**
     * Update instructions
     *
     * The plugin is disabled while it is updated, its preferences are not
     * declared: they are encrypted here, and written as they are. Nothing is
     * changed yet if they cannot be: encryption throws when there is no key.
     */
    protected function update(): bool
    {
        $select = $this->zdb->select(STRIPE_PREFIX . Stripe::TABLE);
        $select->where(['nom_pref' => array_keys(self::SECRETS)]);

        $secrets = [];
        foreach ($this->zdb->execute($select) as $row) {
            if ((string)$row->val_pref !== '') {
                $name = self::SECRETS[$row->nom_pref];
                $secrets[$name] = SecretBox::fromConfig()->seal($row->val_pref, Storage::encryptionContext($name));
            }
        }

        foreach ($secrets as $name => $secret) {
            if (!$this->storePreference($name, $secret)) {
                return false;
            }
        }

        $delete = $this->zdb->delete(STRIPE_PREFIX . Stripe::TABLE);
        $delete->where(['nom_pref' => array_keys(self::SECRETS)]);
        $this->zdb->execute($delete);
        return true;
    }

    /**
     * Store a core preference, that may already exist
     *
     * @param string $name  Preference name
     * @param string $value Encrypted value
     */
    private function storePreference(string $name, string $value): bool
    {
        $storage = new Storage($this->zdb);
        $select = $this->zdb->select(Storage::TABLE);
        $select->where(['nom_pref' => $name]);

        return $this->zdb->execute($select)->count() > 0
            ? $storage->updateOne(name: $name, value: $value)
            : $storage->insertMissing(values: [$name => $value]);
    }
}
