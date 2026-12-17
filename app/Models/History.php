<?php

namespace App\Models;

use App\Homeassistant\PetPublisher;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class History extends Model
{
    protected $table = 'history';
    protected $fillable = ['messageId', 'message', 'pet_id', 'device_id', 'parameters', 'type'];

    protected $casts = [
        'parameters' => 'array',
    ];

    protected static function booted(): void
    {
        // Any IN_USE record that carries a measured weight and a matched pet
        // feeds the pet's Home Assistant weight sensor. Hooking the model
        // instead of one device's pet_out handler covers backfilled matches
        // (history:backfill-pets) and any future device that reports
        // pet_weight. A record without pet_weight (Crystal/Max/Ultra have no
        // scale) or without a matched pet is ignored.
        static::saved(function (History $history) {
            if ($history->type !== 'IN_USE' || $history->pet_id === null) {
                return;
            }

            $parameters = $history->parameters;
            $grams = is_array($parameters) ? ($parameters['pet_weight'] ?? null) : null;

            if ($grams === null) {
                return;
            }

            try {
                $pet = Pet::find($history->pet_id);

                if ($pet !== null) {
                    PetPublisher::publishWeight($pet, ((int) $grams) / 1000);
                }
            } catch (Throwable $e) {
                Log::warning(sprintf('Pet weight publish failed for history %d: %s', $history->id, $e->getMessage()));
            }
        });
    }

    public function pet(): HasOne {
        return $this->hasOne(Pet::class, 'id', 'pet_id');
    }

    public function device(): BelongsTo {
        return $this->belongsTo(Device::class);
    }

    /**
     * Camera captures uploaded under the same eventId this entry's messageId
     * carries (see DevUploadFileInfoV2Controller / PetkitYumshareDual's
     * pet_detect/eat_start handlers - both use the device's own event_id as
     * the messageId, which the camera later tags every clip from the same
     * event with).
     */
    public function media(): HasMany {
        return $this->hasMany(MediaFile::class, 'event_id', 'messageId');
    }

    public function duration(): float {
        return $this->created_at->diffInSeconds($this->updated_at);
    }

    /**
     * event_start/event_end (when the follow-up event's payload carries
     * them - confirmed on W7H's drink_over) are the device's own precise
     * timestamps for the event, not MQTT-arrival timestamps - prefer them
     * over duration()'s created_at/updated_at, which has processing/network
     * latency baked in on both ends.
     */
    public function eventDuration(): int {
        if (isset($this->parameters['event_start'], $this->parameters['event_end'])) {
            return $this->parameters['event_end'] - $this->parameters['event_start'];
        }

        return (int) $this->duration();
    }

    public function message(): string {

        $message = match ($this->type) {
            'IN_USE' => $this->createInUseMessage(),
            'CLEANING' => $this->createCleaningMessage(),
            'MAINTENANCE' => $this->createMaintenanceMessage(),
            'ERROR' => $this->createErrorMessage(),
            'EAT' => $this->createEatMessage(),
            'DRINK' => $this->createDrinkMessage(),
            'DETECT' => $this->createDetectMessage(),
            'WORKING' => $this->createFeedMessage(),
            default => '',
        };

        // pet_id can resolve after the fact (async pet_discern) and applies
        // regardless of event type - surface the name whenever we have one,
        // rather than only for the handful of message strings that embed it.
        // Device faults (ERROR) aren't attributable to a specific pet.
        if ($message !== '' && $this->type !== 'ERROR' && $this->pet) {
            $message .= ' · ' . $this->pet->name;
        }

        return $message;
    }

    public function title(): string {
        return __(sprintf('petkit.history.%s_title', Str::lower($this->type)));
    }

    private function createInUseMessage()
    {
        $params = $this->parameters;

        $duration = $params['time_out'] - $params['time_in'];

        // Not every litter box reports pet_weight (e.g. Purobot Crystal has
        // no weight sensor), so there's no pet to match by weight either.
        if (!isset($params['pet_weight'])) {
            return __('petkit.history.in_use_no_weight', [
                'duration' => $duration,
            ]);
        }

        return __('petkit.history.in_use', [
            // pet_weight is reported in grams by the device — show it in kg.
            'weight' => number_format($params['pet_weight'] / 1000, 2),
            'duration' => $duration,
        ]);
    }

    private function createCleaningMessage()
    {
        return __('petkit.history.cleaning');
    }

    private function createErrorMessage()
    {
        return self::errorLabel($this->parameters['error'] ?? '');
    }

    /**
     * Human label for a device error code. Known codes have translations in
     * lang/en/petkit.php; anything else (a firmware field we have not mapped
     * yet) is shown as a readable label instead of the raw translation key.
     */
    public static function errorLabel(?string $error): string
    {
        if ($error === null || $error === '') {
            return '';
        }

        $key = 'petkit.error.' . $error;

        return Lang::has($key) ? __($key) : Str::headline($error);
    }

    private function createMaintenanceMessage()
    {
        $params = $this->parameters;

        $duration = 0;
        if(isset($params['over_time']) && isset($params['start_time'])) {
            $duration = $params['over_time'] - $params['start_time'];
        }


        return __('petkit.history.maintenance', [
            'duration' => $duration
        ]);
    }

    private function createEatMessage()
    {
        return __('petkit.history.eat', [
            'duration' => $this->eventDuration(),
        ]);
    }

    private function createDrinkMessage()
    {
        return __('petkit.history.drink', [
            'duration' => $this->eventDuration(),
        ]);
    }

    /**
     * Feeder rows (feed_start/feed_over, see HandlesFeederSchedule::mergeHistory()).
     * Decoded the way the Petkit app (13.4.1, D4shHomeRecordAdapter) does it:
     * `result` picks the outcome, and only result 3 (failure), result 7
     * (cancelled) and err_code 8 (door / piled-up food) look at err_code too.
     * result 8 is surplus food control pausing the feed - the D4SH's own log
     * prints "surplus ctrl, feed not allowed,reason:10" for those, which is
     * where the accompanying err_code 10 comes from. The feeder blocks while
     * the camera's leftover estimate (percent) is >= the threshold
     * HandlesSurplusControl::surplusThreshold() sends; feed_over carries
     * neither number, so none is shown here.
     */
    private function createFeedMessage(): string
    {
        $params = $this->parameters ?? [];

        if (!isset($params['result'])) {
            return '';
        }

        $result = (int) $params['result'];
        $errCode = (int) ($params['err_code'] ?? 0);
        $amounts = array_key_exists('real_amount1', $params) || array_key_exists('real_amount2', $params)
            ? sprintf('%d + %d', $params['real_amount1'] ?? 0, $params['real_amount2'] ?? 0)
            : (string) ($params['real_amount'] ?? 0);

        if ($result === 8) {
            return __('petkit.history.feed_skipped_surplus');
        }

        $reason = match (true) {
            $result === 3 => __('petkit.feed_error.' . $errCode),
            $result === 7 => __('petkit.feed_cancel.' . $errCode),
            $errCode === 8 => __('petkit.feed_error.8'),
            default => __('petkit.feed_result.' . $result),
        };

        // __() hands the key back when there's no translation for it.
        if (str_starts_with($reason, 'petkit.')) {
            $reason = __('petkit.history.feed_unknown', ['result' => $result, 'err_code' => $errCode]);
        }

        return __('petkit.history.feed', ['amount' => $amounts, 'reason' => $reason]);
    }

    private function createDetectMessage()
    {
        $count = $this->parameters['count'] ?? 0;

        return $count > 0
            ? __('petkit.history.detect_count', ['count' => $count])
            : __('petkit.history.detect');
    }
}

