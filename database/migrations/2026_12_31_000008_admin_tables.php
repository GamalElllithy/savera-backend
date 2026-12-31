<?php
use Illuminate\Database\Migrations\Migration; use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
 public function up(): void {
  Schema::table('product_variants',fn(Blueprint $t)=>$t->decimal('compare_at_price',12,2)->nullable());
  Schema::create('contact_messages',function(Blueprint $t){$t->id();$t->string('name',190);
   $t->string('email',190)->nullable();$t->string('phone',30)->nullable();$t->text('body');
   $t->timestamp('read_at')->nullable();$t->timestamps();});
  Schema::create('image_rights',function(Blueprint $t){$t->id();$t->string('asset',255);
   $t->string('source',255)->nullable();$t->string('license',190)->nullable();
   $t->boolean('commercial_use')->nullable();$t->string('attribution',255)->nullable();
   $t->string('status',20)->default('unconfirmed'); /* unconfirmed|licensed|replace */
   $t->text('note')->nullable();$t->timestamps();});
 }
 public function down(): void {
  Schema::dropIfExists('image_rights'); Schema::dropIfExists('contact_messages');
  Schema::table('product_variants',fn(Blueprint $t)=>$t->dropColumn('compare_at_price'));
 }
};
