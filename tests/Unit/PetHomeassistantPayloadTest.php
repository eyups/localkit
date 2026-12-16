<?php

namespace Tests\Unit;

use App\Helpers\HomeassistantHelper;
use App\Homeassistant\PetPublisher;
use App\Models\Pet;
use PHPUnit\Framework\TestCase;

/**
 * A Pet is exposed to Home Assistant as its own device with a weight sensor:
 * `sensor.<pet>` (device_class weight, kg, state_class measurement) so HA's
 * recorder keeps the weight history and long-term statistics.
 */
class PetHomeassistantPayloadTest extends TestCase
{
    private function pet(): Pet
    {
        $pet = new Pet([
            'name' => 'Sutlu',
            'weight' => 4.2,
            'birthdate' => '2023-05-01',
            'species' => 'British Shorthair',
            'gender' => 1,
            'sterilised' => true,
            'color' => '#ffffff',
        ]);

        // Not persisted: payload building only reads attributes.
        $pet->id = 7;

        return $pet;
    }

    public function test_pet_topics_live_under_their_own_namespace(): void
    {
        $pet = $this->pet();

        $this->assertSame('localkit/pets/7/weight', HomeassistantHelper::petTopic($pet, 'weight'));
        $this->assertSame('localkit/pets/7/attributes', HomeassistantHelper::petTopic($pet, 'attributes'));
        $this->assertSame('localkit/pets/7', HomeassistantHelper::petTopic($pet));
    }

    public function test_discovery_payload_is_a_weight_sensor_for_the_pet(): void
    {
        $payload = PetPublisher::discoveryPayload($this->pet());

        $this->assertSame('Sutlu', $payload['name']);
        $this->assertSame('sensor.sutlu', $payload['default_entity_id']);
        $this->assertSame('localkit_pet_7_weight', $payload['unique_id']);
        $this->assertSame('localkit/pets/7/weight', $payload['state_topic']);
        $this->assertSame('localkit/pets/7/attributes', $payload['json_attributes_topic']);
        $this->assertSame('weight', $payload['device_class']);
        $this->assertSame('measurement', $payload['state_class']);
        $this->assertSame('kg', $payload['unit_of_measurement']);

        $this->assertSame(['localkit_pet_7'], $payload['device']['identifiers']);
        $this->assertSame('Sutlu', $payload['device']['name']);
        $this->assertSame('Localkit', $payload['device']['manufacturer']);
        $this->assertSame('Pet', $payload['device']['model']);
    }

    public function test_attributes_payload_carries_pet_metadata(): void
    {
        $attributes = PetPublisher::attributesPayload($this->pet());

        $this->assertSame('Sutlu', $attributes['name']);
        $this->assertSame('2023-05-01', $attributes['birthdate']);
        $this->assertSame('British Shorthair', $attributes['species']);
        $this->assertSame('female', $attributes['gender']);
        $this->assertTrue($attributes['sterilised']);
        $this->assertSame('#ffffff', $attributes['color']);
        $this->assertSame(4.2, $attributes['target_weight']);
    }

    public function test_empty_optional_attributes_are_omitted(): void
    {
        $pet = new Pet(['name' => 'Sutlu', 'weight' => 0, 'gender' => 0]);
        $pet->id = 8;

        $attributes = PetPublisher::attributesPayload($pet);

        $this->assertArrayNotHasKey('birthdate', $attributes);
        $this->assertArrayNotHasKey('species', $attributes);
        $this->assertArrayNotHasKey('color', $attributes);
        $this->assertArrayNotHasKey('target_weight', $attributes);
        $this->assertSame('male', $attributes['gender']);
    }
}
