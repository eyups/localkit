<?php

namespace App\Helpers;

use App\Models\BluetoothDevice;
use App\Models\Device;
use App\Models\Pet;

class HomeassistantHelper
{

    public static function configTopic(string $entityName, string $entity, Device|BluetoothDevice $device): string{
        return sprintf(
            '%s/%s/%s/%s/config',
            config('petkit.discovery_prefix'),
            $entity,
            $device->serial_number,
            $entityName
        );
    }

    public static function deviceTopic(Device|BluetoothDevice $device): string{
        if($device instanceof BluetoothDevice){
            return sprintf('localkit/%s/%s', $device->type, $device->mac);
        }
        return sprintf('localkit/%s/%s', $device->productKey(), $device->deviceName());
    }

    /**
     * State/attribute topic for a Pet entity under localkit/pets/<id>/<suffix>.
     * Pets are not devices and have no productKey/deviceName, so they get
     * their own namespace instead of reusing deviceTopic().
     */
    public static function petTopic(Pet $pet, string $suffix = ''): string{
        return trim(sprintf('localkit/pets/%d/%s', $pet->id, $suffix), '/');
    }
}
