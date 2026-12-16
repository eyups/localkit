<?php

namespace App\Console\Commands;

use App\Helpers\HomeassistantHelper;
use App\Homeassistant\AutoDiscoveryService;
use App\Homeassistant\HomeassistantTopicService;
use App\Homeassistant\PetPublisher;
use App\Models\BluetoothDevice;
use App\Models\Device;
use App\Models\Pet;
use Exception;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use PhpMqtt\Client\Facades\MQTT;

class LocalkitHomeassistant extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'localkit:homeassistant';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Command description';

    /**
     * Execute the console command.
     */
    public function handle()
    {
        if(!config('app.enable.homeassistant')) {
            return Command::SUCCESS;
        }
        $mqtt = MQTT::connection('homeassistant');

        $devices = Device::all();
        $bluetoothDevices = BluetoothDevice::all();

        $devices = collect($devices)->merge($bluetoothDevices);


        $devices->each(function (Device|BluetoothDevice $device) use ($mqtt) {

            if($device instanceof BluetoothDevice) {
                $definition = $device->device();
                $configuration = $device->configuration();
            } else {
                $definition = $device->definition();
                $configuration = $definition->configurationDefinition();
            }

            $mqtt->publish(HomeassistantHelper::deviceTopic($device), $definition->toHomeassistant(), 0, true);


            $service = new AutoDiscoveryService($mqtt);

            $service->discover($configuration, $device);
        });


        // Pets are not MQTT devices, but each one is exposed as an HA device
        // with a weight sensor (see PetPublisher).
        Pet::all()->each(function (Pet $pet) {
            try {
                PetPublisher::publishDiscovery($pet);
            } catch (Exception $e) {
                Log::error(sprintf('Pet discovery failed for pet %d: %s', $pet->id, $e->getMessage()));
            }
        });

        $service = new HomeassistantTopicService($devices);

        $mqtt->subscribe('localkit/#', function ($topic, $message) use ($service) {
            $message = str_replace(['True', 'False'], ['true', 'false'], $message);
            $service->resolve($topic, json_decode($message, false));
        });

        $mqtt->loop(true);
    }
}
