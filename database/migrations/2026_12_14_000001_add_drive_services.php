<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('drive_entries', function (Blueprint $t) {
            $t->foreignUlid('vehicle_id')->constrained()->cascadeOnDelete();
            $t->uuid('entry_id');
            $t->primary(['vehicle_id', 'entry_id']);
            $t->string('kind', 16)->nullable();
            $t->dateTime('occurred_at', 6)->nullable();
            $t->text('payload')->nullable();
            $t->timestamps();
        });
        Schema::create('drive_usage', function (Blueprint $t) {
            $t->id();
            $t->foreignUlid('user_id')->nullable()->constrained()->nullOnDelete();
            $t->decimal('cost', 16, 6)->nullable();
            $t->timestamp('created_at')->index();
        });
        Schema::create('drive_insights', function (Blueprint $t) {
            $t->id();
            $t->foreignUlid('vehicle_id')->constrained()->cascadeOnDelete();
            $t->string('kind', 16);
            $t->text('payload');
            $t->timestamps();
        });
        Schema::create('drive_groups', function (Blueprint $t) {
            $t->ulid('id')->primary();
            $t->foreignUlid('owner_id')->constrained('users')->cascadeOnDelete();
            $t->foreignUlid('vehicle_id')->nullable()->constrained()->cascadeOnDelete();
            $t->string('name', 80);
            $t->boolean('private');
            $t->string('invite', 32)->unique();
            $t->timestamps();
        });
        Schema::create('drive_members', function (Blueprint $t) {
            $t->foreignUlid('group_id')->constrained('drive_groups')->cascadeOnDelete();
            $t->foreignUlid('user_id')->constrained()->cascadeOnDelete();
            $t->boolean('scores')->default(false);
            $t->primary(['group_id', 'user_id']);
            $t->timestamps();
        });
        Schema::create('drive_posts', function (Blueprint $t) {
            $t->id();
            $t->foreignUlid('group_id')->constrained('drive_groups')->cascadeOnDelete();
            $t->foreignUlid('user_id')->constrained()->cascadeOnDelete();
            $t->text('body');
            $t->timestamps();
        });
        Schema::create('drive_support', function (Blueprint $t) {
            $t->ulid('id')->primary();
            $t->foreignUlid('user_id')->constrained()->cascadeOnDelete();
            $t->string('topic');
            $t->text('body');
            $t->text('reply')->nullable();
            $t->timestamps();
        });
        Schema::create('drive_invites', function (Blueprint $t) {
            $t->foreignUlid('user_id')->constrained()->cascadeOnDelete();
            $t->primary('user_id');
            $t->string('code', 20)->unique();
            $t->foreignUlid('referred_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });
        Schema::create('drive_receipts', function (Blueprint $t) {
            $t->foreignUlid('record_id')->constrained('vehicle_maintenance_records')->cascadeOnDelete();
            $t->primary('record_id');
            $t->longText('encrypted');
            $t->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['usage', 'receipts', 'invites', 'support', 'posts', 'members', 'groups', 'insights', 'entries'] as $table) {
            Schema::dropIfExists('drive_'.$table);
        }
    }
};
