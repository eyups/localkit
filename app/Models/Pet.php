<?php

namespace App\Models;

use App\Homeassistant\PetPublisher;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class Pet extends Model
{
    protected $fillable = ['name', 'color', 'weight', 'birthdate', 'species', 'gender', 'sterilised'];

    protected static function booted(): void
    {
        // Keep the Home Assistant pet device in sync when a pet is added,
        // renamed or edited in the panel (PetPublisher is a no-op when the
        // Home Assistant bridge is disabled).
        static::saved(function (Pet $pet) {
            try {
                PetPublisher::publishDiscovery($pet);
            } catch (Throwable $e) {
                Log::warning(sprintf('Pet discovery failed for pet %d: %s', $pet->id, $e->getMessage()));
            }
        });

        static::deleted(function (Pet $pet) {
            try {
                PetPublisher::removeDiscovery($pet);
            } catch (Throwable $e) {
                Log::warning(sprintf('Pet discovery removal failed for pet %d: %s', $pet->id, $e->getMessage()));
            }
        });
    }

    public function images(): HasMany
    {
        return $this->hasMany(PetImage::class)->orderBy('sort_order');
    }

    public function histories(): HasMany
    {
        return $this->hasMany(History::class, 'pet_id')->latest();
    }

    /**
     * Reconciles this pet's images with a plain ordered array of storage
     * paths (the shape the admin form's FileUpload field works with),
     * matching by path so an existing PetImage's id - and thus the discern
     * reference id a device already has cached - survives reordering or
     * unrelated field edits. Only additions/removals get new/deleted rows.
     *
     * @return bool Whether any new photo was added (existing devices need
     *               telling to re-fetch discern references - see
     *               PublishDiscernUpdate).
     */
    public function syncImages(array $paths): bool
    {
        $paths = array_values($paths);
        $existing = $this->images()->get()->keyBy('path');
        $keepPaths = [];
        $added = false;

        foreach ($paths as $index => $path) {
            $image = $existing->get($path);

            if ($image) {
                if ($image->sort_order !== $index) {
                    $image->update(['sort_order' => $index]);
                }
            } else {
                $this->images()->create(['path' => $path, 'sort_order' => $index]);
                $added = true;
            }

            $keepPaths[] = $path;
        }

        $this->images()->whereNotIn('path', $keepPaths)->delete();

        return $added;
    }

    /**
     * Resolve the pet a scale reading belongs to.
     *
     * With exactly one pet the scale can only be measuring that pet, so any
     * plausible weight is attributed to it. Relying on the ±0.5 kg window
     * alone left 80% of the Pura Max's IN_USE rows unmatched once the cat
     * drifted away from the weight stored on the pet record (2.5 kg profile
     * vs ~3 kg actual) - and an unmatched row never shows up on the pet's
     * activity page.
     *
     * With several pets the stored weight still decides, nearest first.
     */
    public static function nearestWeight(float $weight)
    {
        $pets = Pet::all();

        if ($pets->count() === 1) {
            return ($weight >= 0.5 && $weight <= 15) ? $pets->first() : null;
        }

        $range = .5;

        return Pet::query()->where('weight', '>=', $weight - $range)
            ->where('weight', '<=', $weight + $range)
            ->orderBy(DB::raw('ABS(weight - ' . $weight . ')'))
            ->first();
    }
}
