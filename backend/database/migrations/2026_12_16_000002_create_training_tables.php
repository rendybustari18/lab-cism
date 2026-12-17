<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (app()->environment('production') || ! config('app.training_routes_enabled')) {
            return;
        }

        if (! Schema::connection('training')->hasTable('training_lab')) Schema::connection('training')->create('training_lab', function (Blueprint $t) {
            $t->id(); $t->string('case_key'); $t->unsignedBigInteger('owner_id')->nullable();
            $t->string('name')->default(''); $t->text('content')->nullable(); $t->decimal('stock',12,2)->default(0); $t->decimal('reserved',12,2)->default(0); $t->decimal('quantity',12,2)->default(0); $t->string('status')->default(''); $t->string('role')->default('requester'); $t->string('password_hash')->nullable(); $t->timestamps();
            $t->unique(['case_key','id']); $t->index(['case_key','owner_id']);
        });
        if (! Schema::connection('training')->hasTable('training_audits')) Schema::connection('training')->create('training_audits', function (Blueprint $t) { $t->id(); $t->string('case_key'); $t->unsignedBigInteger('actor_id')->nullable(); $t->string('event'); $t->json('details')->nullable(); $t->timestamps(); });
    }
    public function down(): void
    {
        if (app()->environment('production') || ! config('app.training_routes_enabled')) {
            return;
        }

        Schema::connection('training')->dropIfExists('training_audits');
        Schema::connection('training')->dropIfExists('training_lab');
    }
};
