<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PeeringdbIx extends Model
{
    protected $table = 'pdb_ix';
    protected $primaryKey = 'pdb_ix_id';
    public $timestamps = false;
    protected $fillable = ['ix_id', 'name', 'asn', 'timestamp'];
}
