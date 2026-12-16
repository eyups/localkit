<?php

namespace App\Homeassistant;

use App\Helpers\HomeassistantHelper;
use App\Models\Pet;
use Illuminate\Support\Str;
use PhpMqtt\Client\Facades\MQTT;

/**
 * Exposes every Pet as a Home Assistant device with one weight sensor.
 *
 * The weight comes from the litter box's `pet_out` event (`pet_weight` in
 * grams) - the same reading localkit already stores in its own History. Here
 * it is republished as a retained MQTT state, so HA's recorder builds the
 * weight history on its side; `state_class: measurement` additionally makes
 * it eligible for HA long-term statistics.
 *
 * Discovery is published by the `localkit:homeassistant` daemon on boot and
 * again whenever a Pet record is saved (new pet, renamed, ...). The state is
 * retained: HA gets the latest weight as soon as it subscribes, and a broker
 * restart only loses it until the next litter-box visit.
 */
class PetPublisher
{
    public static function publishDiscovery(Pet $pet): void
    {
        if (! config('app.enable.homeassistant')) {
            return;
        }

        $mqtt = MQTT::connection('homeassistant-publisher');

        try {
            $mqtt->publish(
                self::discoveryTopic($pet),
                json_encode(self::discoveryPayload($pet)),
                0,
                true
            );

            $mqtt->publish(
                HomeassistantHelper::petTopic($pet, 'attributes'),
                json_encode(self::attributesPayload($pet)),
                0,
                true
            );

            $weight = self::latestWeight($pet);

            if ($weight !== null) {
                self::publishOn($mqtt, $pet, $weight);
            }
        } finally {
            $mqtt->disconnect();
        }
    }

    public static function publishWeight(Pet $pet, float $kilograms): void
    {
        if (! config('app.enable.homeassistant')) {
            return;
        }

        $mqtt = MQTT::connection('homeassistant-publisher');

        try {
            self::publishOn($mqtt, $pet, $kilograms);
        } finally {
            $mqtt->disconnect();
        }
    }

    /**
     * Removes the discovered entity from Home Assistant by publishing an
     * empty retained config payload - the MQTT discovery convention.
     */
    public static function removeDiscovery(Pet $pet): void
    {
        if (! config('app.enable.homeassistant')) {
            return;
        }

        $mqtt = MQTT::connection('homeassistant-publisher');

        try {
            $mqtt->publish(self::discoveryTopic($pet), '', 0, true);
            $mqtt->publish(HomeassistantHelper::petTopic($pet, 'attributes'), '', 0, true);
        } finally {
            $mqtt->disconnect();
        }
    }

    public static function discoveryTopic(Pet $pet): string
    {
        return sprintf(
            '%s/sensor/localkit_pet_%d/weight/config',
            config('petkit.discovery_prefix'),
            $pet->id
        );
    }

    public static function discoveryPayload(Pet $pet): array
    {
        return [
            // The entity is the cat: its state is the weight in kg. name is
            // null so the friendly name is just the device (pet) name instead
            // of "Sutlu Sutlu"; default_entity_id keeps the entity id as
            // sensor.<pet> (object_id was removed from MQTT discovery in HA
            // 2026.8).
            'name' => null,
            'default_entity_id' => 'sensor.' . Str::slug($pet->name, '_'),
            'unique_id' => sprintf('localkit_pet_%d_weight', $pet->id),
            'state_topic' => HomeassistantHelper::petTopic($pet, 'weight'),
            'json_attributes_topic' => HomeassistantHelper::petTopic($pet, 'attributes'),
            'device_class' => 'weight',
            'state_class' => 'measurement',
            'unit_of_measurement' => 'kg',
            'icon' => 'mdi:cat',
            'device' => [
                'identifiers' => [sprintf('localkit_pet_%d', $pet->id)],
                'name' => $pet->name,
                'manufacturer' => 'Localkit',
                'model' => 'Pet',
                'serial_number' => sprintf('pet_%d', $pet->id),
            ],
        ];
    }

    public static function attributesPayload(Pet $pet): array
    {
        return array_filter([
            'name' => $pet->name,
            'birthdate' => $pet->birthdate,
            'species' => $pet->species,
            'gender' => $pet->gender === null ? null : ($pet->gender ? 'female' : 'male'),
            'sterilised' => (bool) $pet->sterilised,
            'color' => $pet->color,
            'target_weight' => $pet->weight > 0 ? (float) $pet->weight : null,
        ], fn ($value) => $value !== null && $value !== '');
    }

    /**
     * Most recent measured weight (kg) from localkit's own history, if any.
     * The pet's stored `weight` is the matching baseline, not a measurement,
     * so it is not published as a state.
     */
    public static function latestWeight(Pet $pet): ?float
    {
        $history = $pet->histories()->where('type', 'IN_USE')->first();
        $grams = $history?->parameters['pet_weight'] ?? null;

        return $grams === null ? null : round($grams / 1000, 2);
    }

    private static function publishOn($mqtt, Pet $pet, float $kilograms): void
    {
        $mqtt->publish(
            HomeassistantHelper::petTopic($pet, 'weight'),
            number_format($kilograms, 2, '.', ''),
            0,
            true
        );
    }
}
