<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * HC_PACK changes made in the app over the shared-drive index: a row with a
 * file adds or replaces that path; `removed` takes the path out of the pack.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('media_pack_files', function (Blueprint $table): void {
            $table->id();
            $table->string('path', 400)->unique()->comment('Place in the pack, e.g. 001 Logos/001 Projects/001 HC/001_HC.svg');
            $table->string('stored', 500)->nullable()->comment('Where the uploaded file is kept; null when removed');
            $table->unsignedBigInteger('size')->default(0);
            $table->boolean('removed')->default(false);
            $table->foreignId('employee_id')->nullable()->constrained('employees')->nullOnDelete()->comment('Who made the change');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('media_pack_files');
    }
};
