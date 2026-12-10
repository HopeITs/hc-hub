<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Each person's own home screen, per role they work under: which tiles they
 * show, in what order and size, which are pinned and where. Kept on the
 * server so the layout follows them from the office computer to the phone.
 * Every stored layout is cleaned by App\Support\Home\HomeLayout before use.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('home_layouts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('role')->comment('The role the layout is kept under: the viewed-as role, else the first real one; none without a role');
            $table->json('layout')->nullable()->comment('[{key, size: CxR, pinned, hidden, style?, fixed?, min?, at?}] in display order; null: the role default');
            $table->timestamps();

            $table->unique(['user_id', 'role']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('home_layouts');
    }
};
