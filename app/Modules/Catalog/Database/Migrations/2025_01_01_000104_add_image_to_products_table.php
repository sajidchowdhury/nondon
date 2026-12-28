<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Adds the catalog photo pointer to products — the filename (e.g. 001.png)
     * the bulk-setup flow matches against, NOT the stored file itself.
     *
     * How the two bulk systems connect (owner request, 2026-12-28):
     *   1. Excel import — the workbook's Image column carries the file NAME
     *      only ("001.png"); the row imports with `image = '001.png'`.
     *   2. Bulk image upload — a drag-and-drop surface (≤5 files per drop,
     *      each < 1 MB) stores the files on the public disk under
     *      product-images/ keeping their original names. A file whose name
     *      equals a product's `image` value automatically "links" to that
     *      product — no per-product attachment step, no size-wise pricing,
     *      the URL is derived (Product::imageUrl()).
     *
     * The column is nullable: products may exist (and sell) without photos;
     * the UI renders an initials tile instead of an <img> when null.
     */
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->string('image', 255)->nullable()->after('category');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn('image');
        });
    }
};
