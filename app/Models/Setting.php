<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class Setting extends Model
{
    protected $primaryKey = 'key';
    public $incrementing = false;
    protected $keyType = 'string';
    protected $fillable = ['key','value','is_missing_client_input','updated_by'];
    protected $casts = ['value'=>'array','is_missing_client_input'=>'boolean'];
}
