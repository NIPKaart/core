<?php

namespace App\Models;

use App\Enums\ParkingOrientation;
use App\Traits\Confirmable;
use App\Traits\Favoritable;
use App\Traits\HasParkingLocation;
use App\Traits\Reportable;
use Database\Factories\ParkingMunicipalFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ParkingMunicipal extends Model
{
    /** @use HasFactory<ParkingMunicipalFactory> */
    use Confirmable, Favoritable, HasFactory, HasParkingLocation, Reportable;

    protected $table = 'parking_municipal_spaces';

    protected $hidden = ['source_record', 'geometry_derivation', 'last_imported_values', 'published_import_id', 'publishedImport'];

    protected $primaryKey = 'id';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'id',
        'country_id',
        'province_id',
        'municipality_id',
        'number',
        'street',
        'orientation',
        'longitude',
        'latitude',
        'visibility',
    ];

    /**
     * The attributes that should be cast to native types.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'source_record' => 'array',
        'geometry_derivation' => 'array',
        'last_imported_values' => 'array',
        'missing_since' => 'immutable_datetime',
        'last_checked_at' => 'immutable_datetime',
        'orientation' => ParkingOrientation::class,
        'updated_at' => 'datetime',
        'created_at' => 'datetime',
        'visibility' => 'boolean',
        'latitude' => 'float',
        'longitude' => 'float',
        'number' => 'integer',
    ];

    /** Explicit visibility decisions supersede automatic absence tracking. */
    public function setVisibilityAttribute(bool $value): void
    {
        $this->attributes['visibility'] = $value;
        if ($this->exists) {
            $this->attributes['missing_since'] = null;
        }
    }

    /** Remove shortcuts only when their target is explicitly unpublished or deleted. */
    protected static function booted(): void
    {
        static::deleted(function (self $place): void {
            Favorite::whereMorphedTo('favoritable', $place)->delete();
        });
        static::updated(function (self $place): void {
            if ($place->wasChanged('visibility') && ! $place->visibility) {
                Favorite::whereMorphedTo('favoritable', $place)->delete();
            }
        });
    }

    public function publishedImport(): BelongsTo
    {
        return $this->belongsTo(DatasetImport::class, 'published_import_id');
    }

    public function country(): BelongsTo
    {
        return $this->belongsTo(Country::class);
    }

    /**
     * Get the province that owns the ParkingSpace
     */
    public function province(): BelongsTo
    {
        return $this->belongsTo(Province::class);
    }

    /**
     * Get the municipality that owns the ParkingMunicipal
     */
    public function municipality(): BelongsTo
    {
        return $this->belongsTo(Municipality::class);
    }
}
