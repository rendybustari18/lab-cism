<?php

use Illuminate\Database\Migrations\Migration;

// Preserve the migration identifier without provisioning training fixtures.
return new class extends Migration {
    public function up(): void {}
    public function down(): void {}
};
