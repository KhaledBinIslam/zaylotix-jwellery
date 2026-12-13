<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Ornaments (imitation / fashion / jorowa jewellery sold BY THE PIECE, no gold weight). docs/jewellery/15_ORNAMENTS.md
 *
 *  - ornament_products: the business-wide catalogue (code and barcode unique per business). Prices DECIMAL(16,2).
 *  - ornament_stocks: one row per (product, branch): quantity (integer, CHECK >= 0) and `value` = the cost of exactly
 *    those pieces (DECIMAL, CHECK >= 0). Changed only by App\Support\Ornaments\OrnamentService under a row lock.
 *    The sum of `value` over a business equals the ledger balance of ORNAMENT_INVENTORY (moving average at cost).
 *  - ornament_movements: APPEND-ONLY (no update / no delete triggers on MySQL/MariaDB and SQLite). qty_delta is signed.
 *    (product, shop, type, reference_type, reference_id) is unique: a sale / return / client submit is applied once.
 *  - invoice_ornament_lines: APPEND-ONLY snapshots of the ornament part of an invoice.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ornament_products', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained('shops')->restrictOnDelete();
            $table->string('code', 40);
            $table->string('barcode', 64)->nullable();
            $table->string('name_bn', 255);
            $table->string('name_en', 255)->nullable();
            $table->string('category', 60)->nullable();
            $table->decimal('cost_price', 16, 2)->default(0);
            $table->decimal('sale_price', 16, 2);
            $table->unsignedInteger('low_stock_level')->default(0);
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();

            $table->unique(['business_id', 'code'], 'ornament_products_code_unique');
            $table->unique(['business_id', 'barcode'], 'ornament_products_barcode_unique');
            $table->index(['business_id', 'category']);
            $table->index(['business_id', 'name_bn']);
        });

        Schema::create('ornament_stocks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained('shops')->restrictOnDelete();
            $table->foreignId('shop_id')->constrained('shops')->restrictOnDelete();      // the branch holding the pieces
            $table->foreignId('product_id')->constrained('ornament_products')->restrictOnDelete();
            $table->integer('quantity')->default(0);
            $table->decimal('value', 16, 2)->default(0);                                 // cost of exactly these pieces
            $table->timestamps();

            $table->unique(['product_id', 'shop_id'], 'ornament_stocks_one_per_branch');
            $table->index(['shop_id', 'quantity']);
        });

        Schema::create('ornament_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained('shops')->restrictOnDelete();
            $table->foreignId('shop_id')->constrained('shops')->restrictOnDelete();
            $table->foreignId('product_id')->constrained('ornament_products')->restrictOnDelete();
            $table->string('type', 16);
            $table->integer('qty_delta');
            $table->integer('qty_after');
            $table->decimal('unit_cost', 16, 2)->nullable();
            $table->decimal('value_delta', 16, 2);                                       // signed cost moved in/out
            $table->string('source', 12)->nullable();                                    // received: opening | purchase
            $table->string('paid_with', 12)->nullable();
            $table->unsignedBigInteger('supplier_party_id')->nullable();
            $table->text('reason')->nullable();
            $table->string('reference_type', 40)->nullable();
            $table->string('reference_id', 64)->nullable();
            $table->foreignId('counterpart_shop_id')->nullable()->constrained('shops')->restrictOnDelete();
            $table->unsignedBigInteger('journal_id')->nullable();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['product_id', 'id']);
            $table->index(['shop_id', 'created_at']);
            $table->unique(['product_id', 'shop_id', 'type', 'reference_type', 'reference_id'], 'ornament_movements_once_per_reference');
        });

        Schema::create('invoice_ornament_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('invoice_id')->constrained('invoices')->restrictOnDelete();
            $table->foreignId('shop_id')->constrained('shops')->restrictOnDelete();
            $table->foreignId('product_id')->constrained('ornament_products')->restrictOnDelete();
            $table->string('code', 40);
            $table->string('name', 255);
            $table->string('category', 60)->nullable();
            $table->unsignedInteger('quantity');
            $table->decimal('unit_price', 16, 2);
            $table->string('price_source', 10);
            $table->decimal('subtotal', 16, 2);
            $table->decimal('line_discount', 16, 2);
            $table->decimal('taxable', 16, 2);
            $table->decimal('tax', 16, 2);
            $table->decimal('line_total', 16, 2);
            $table->decimal('unit_cost', 16, 2);
            $table->decimal('cost_total', 16, 2);
            $table->timestamp('created_at')->useCurrent();

            $table->index('invoice_id');
            $table->index('product_id');
        });

        $this->guards();
    }

    public function down(): void
    {
        foreach (['invoice_ornament_lines', 'ornament_movements', 'ornament_stocks', 'ornament_products'] as $t) {
            Schema::dropIfExists($t);
        }
    }

    private function guards(): void
    {
        $driver = Schema::getConnection()->getDriverName();
        $mysql = in_array($driver, ['mysql', 'mariadb'], true);
        if (! $mysql && $driver !== 'sqlite') {
            return;
        }

        $inBusiness = fn (string $col) => "EXISTS (SELECT 1 FROM shops s WHERE s.id = NEW.{$col} AND COALESCE(s.parent_shop_id, s.id) = NEW.business_id)";
        $productInBusiness = 'EXISTS (SELECT 1 FROM ornament_products p WHERE p.id = NEW.product_id AND p.business_id = NEW.business_id)';

        $rules = [
            'ornament_products' => [
                'ornament_products_prices' => 'NEW.cost_price >= 0 AND NEW.sale_price >= 0',
                'ornament_products_business_root' => 'EXISTS (SELECT 1 FROM shops s WHERE s.id = NEW.business_id AND s.parent_shop_id IS NULL)',
            ],
            'ornament_stocks' => [
                'ornament_stocks_quantity_not_negative' => 'NEW.quantity >= 0',
                'ornament_stocks_value_not_negative' => 'NEW.value >= 0',
                'ornament_stocks_branch_in_business' => $inBusiness('shop_id'),
                'ornament_stocks_product_in_business' => $productInBusiness,
            ],
            'ornament_movements' => [
                'ornament_movements_type_allowed' => "NEW.type IN ('received','sold','returned','adjustment','transfer_out','transfer_in')",
                'ornament_movements_qty_nonzero' => 'NEW.qty_delta <> 0 AND NEW.qty_after >= 0',
                'ornament_movements_reason_required' => "NEW.type <> 'adjustment' OR (NEW.reason IS NOT NULL AND NEW.reason <> '')",
                'ornament_movements_branch_in_business' => $inBusiness('shop_id'),
                'ornament_movements_product_in_business' => $productInBusiness,
            ],
            'invoice_ornament_lines' => [
                'invoice_ornament_lines_quantity' => 'NEW.quantity > 0',
                'invoice_ornament_lines_price_source' => "NEW.price_source IN ('stored','manual')",
                'invoice_ornament_lines_same_branch' => 'EXISTS (SELECT 1 FROM invoices i WHERE i.id = NEW.invoice_id AND i.shop_id = NEW.shop_id)',
            ],
        ];

        foreach ($rules as $table => $set) {
            $events = in_array($table, ['ornament_products', 'ornament_stocks'], true) ? ['insert', 'update'] : ['insert'];
            foreach ($events as $event) {
                $when = strtoupper($event);
                if ($mysql) {
                    $body = '';
                    foreach ($set as $name => $pred) {
                        $body .= "IF NOT ({$pred}) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '{$name}'; END IF;\n";
                    }
                    DB::unprepared("CREATE TRIGGER {$table}_check_{$event} BEFORE {$when} ON {$table} FOR EACH ROW BEGIN {$body} END");
                } else {
                    $body = '';
                    foreach ($set as $name => $pred) {
                        $body .= "SELECT RAISE(ABORT, '{$name}') WHERE NOT ({$pred});\n";
                    }
                    DB::unprepared("CREATE TRIGGER {$table}_check_{$event} BEFORE {$when} ON {$table} BEGIN {$body} END");
                }
            }
        }

        foreach (['ornament_movements', 'invoice_ornament_lines'] as $table) {
            $msg = "{$table} is append-only: rows cannot be changed or deleted";
            if ($mysql) {
                DB::unprepared("CREATE TRIGGER {$table}_no_update BEFORE UPDATE ON {$table} FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '{$msg}'");
                DB::unprepared("CREATE TRIGGER {$table}_no_delete BEFORE DELETE ON {$table} FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '{$msg}'");
            } else {
                DB::unprepared("CREATE TRIGGER {$table}_no_update BEFORE UPDATE ON {$table} BEGIN SELECT RAISE(ABORT, '{$msg}'); END");
                DB::unprepared("CREATE TRIGGER {$table}_no_delete BEFORE DELETE ON {$table} BEGIN SELECT RAISE(ABORT, '{$msg}'); END");
            }
        }
    }
};
