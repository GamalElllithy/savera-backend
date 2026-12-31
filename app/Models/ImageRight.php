<?php
namespace App\Models; use Illuminate\Database\Eloquent\Model;
class ImageRight extends Model { protected $fillable=['asset','source','license','commercial_use','attribution','status','note'];
 protected $casts=['commercial_use'=>'boolean']; }
