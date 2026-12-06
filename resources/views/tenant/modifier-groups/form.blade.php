@extends('layouts.app')

@section('title', $title)

@section('content')
@php
    $existingModifiers = old('modifiers');
    if ($existingModifiers === null) {
        $existingModifiers = $group->exists
            ? $group->modifiers->map(fn ($modifier) => [
                'id'                => $modifier->id,
                'name'              => $modifier->name,
                'price_delta'       => $modifier->price_delta,
                'linked_product_id' => $modifier->linked_product_id,
                'consume_stock'     => $modifier->consume_stock ? 1 : 0,
                'linked_quantity'   => $modifier->linked_quantity,
                'linked_unit_id'    => $modifier->linked_unit_id,
                'is_default'        => $modifier->is_default ? 1 : 0,
                'sort_order'        => $modifier->sort_order,
                'status'            => $modifier->status,
            ])->values()->all()
            : [
                ['name' => '', 'price_delta' => 0, 'linked_product_id' => '', 'consume_stock' => 0, 'linked_quantity' => '', 'linked_unit_id' => '', 'is_default' => 0, 'sort_order' => 0, 'status' => 'active'],
            ];
    }
@endphp

<div class="content-wrapper">
    <div class="content">
        <div class="container-fluid">
            <div class="page-header">
                <div class="row align-items-center">
                    <div class="col">
                        <h3 class="page-title">{{ $title }}</h3>
                    </div>
                    <div class="col-auto">
                        <a href="{{ url('/modifier-groups') }}" class="btn btn-light">Back</a>
                    </div>
                </div>
            </div>

            @if(session('status'))
                <div class="alert alert-success alert-dismissible">
                    {{ session('status') }}
                    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                </div>
            @endif

            @if($errors->any())
                <div class="alert alert-danger">
                    <ul class="mb-0">
                        @foreach($errors->all() as $error)
                            <li>{{ $error }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif

            <form method="POST" action="{{ $group->exists ? url('/modifier-groups/' . $group->id) : url('/modifier-groups') }}">
                @csrf
                @if($group->exists)
                    @method('PUT')
                @endif

                <div class="card mb-4">
                    <div class="card-header"><strong>Group Rules</strong></div>
                    <div class="card-body">
                        <div class="row g-3">
                            <div class="col-md-4">
                                <label class="form-label">Name <span class="text-danger">*</span></label>
                                <input type="text" name="name" class="form-control" maxlength="190" required value="{{ old('name', $group->name) }}" placeholder="Crust, Toppings, Sauces">
                            </div>
                            <div class="col-md-3">
                                <label class="form-label">Branch</label>
                                <select name="branch_id" class="form-select">
                                    <option value="">All Branches</option>
                                    @foreach($branches as $branch)
                                        <option value="{{ $branch->id }}" @selected(old('branch_id', $group->branch_id) == $branch->id)>{{ $branch->name }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="col-md-2">
                                <label class="form-label">Min Select</label>
                                <input type="number" name="min_select" min="0" step="1" class="form-control" value="{{ old('min_select', $group->min_select ?? 0) }}">
                            </div>
                            <div class="col-md-2">
                                <label class="form-label">Max Select</label>
                                <input type="number" name="max_select" min="1" step="1" class="form-control" value="{{ old('max_select', $group->max_select) }}" placeholder="Any">
                            </div>
                            <div class="col-md-1">
                                <label class="form-label">Sort</label>
                                <input type="number" name="sort_order" min="0" step="1" class="form-control" value="{{ old('sort_order', $group->sort_order ?? 0) }}">
                            </div>
                            <div class="col-md-3">
                                <label class="form-label">Status</label>
                                <select name="status" class="form-select">
                                    <option value="active" @selected(old('status', $group->status ?? 'active') === 'active')>Active</option>
                                    <option value="inactive" @selected(old('status', $group->status) === 'inactive')>Inactive</option>
                                </select>
                            </div>
                            <div class="col-md-3 d-flex align-items-end">
                                <div class="form-check mb-2">
                                    <input type="checkbox" name="is_required" value="1" class="form-check-input" id="is-required" @checked(old('is_required', $group->is_required))>
                                    <label for="is-required" class="form-check-label">Required group</label>
                                </div>
                            </div>
                            {{-- ONLINE-ORDERING-1: only on a plan with Online Ordering. "Website only" never reaches the POS. --}}
                            @if(\App\Support\OnlineOrdering::enabledForTenant())
                                <div class="col-md-3">
                                    <label class="form-label" for="channel">Show on</label>
                                    <select name="channel" id="channel" class="form-select">
                                        @foreach(\App\Models\Tenant\ModifierGroup::CHANNELS as $value => $label)
                                            <option value="{{ $value }}" @selected(old('channel', $group->channel ?? 'pos') === $value)>{{ $label }}</option>
                                        @endforeach
                                    </select>
                                    <div class="form-text">"Website only" never shows on the POS.</div>
                                </div>
                            @endif
                        </div>
                    </div>
                </div>

                <div class="card mb-4">
                    <div class="card-header d-flex align-items-center justify-content-between">
                        <strong>Modifier Options</strong>
                        <button type="button" class="btn btn-sm btn-outline-primary" id="add-modifier-row">Add Option</button>
                    </div>
                    <div class="card-body">
                        <div class="alert alert-light border small mb-3">
                            <i class="ti ti-info-circle me-1"></i>
                            Use modifiers for add-ons or choices shown in POS — e.g. <strong>Extra Cheese</strong>, <strong>Extra Patty</strong>, <strong>No Onion</strong>, Spice Level.
                            <strong>Price Delta</strong> changes the customer price.
                            <strong>Consume Stock</strong> deducts a linked inventory product when the sale is completed — leave it off for note-only options like <em>No Onion</em>.
                            <div class="mt-1 text-muted">
                                Example: &nbsp;Extra Cheese → +100, deduct 1 Cheese Slice &nbsp;·&nbsp; Extra Patty → +250, deduct 1 Beef Patty &nbsp;·&nbsp; No Onion → 0, no stock.
                            </div>
                            {{-- WEBSITE-ADDON-OWN-LINE-1 --}}
                            <div class="mt-1">
                                <strong>Website:</strong> a paid option with a <strong>Linked Product</strong> comes into the order as that product, on its own line — like the cashier rings it.
                                Example: Extra Sauce +100 linked to the item <em>Sauce</em> → bill: Sauce 2 × 100.
                                <div class="text-muted" dir="rtl" lang="ur">ویب سائٹ: پیسے والا آپشن اگر کسی پروڈکٹ سے جڑا ہو تو آرڈر میں وہ پروڈکٹ اپنی الگ لائن بن کر آتا ہے، جیسے کیشیئر ڈالتا ہے۔</div>
                            </div>
                        </div>
                        <div class="table-responsive">
                            <table class="table align-middle mb-0" id="modifier-options-table">
                                <thead class="thead-light">
                                    <tr>
                                        <th style="min-width:140px">Name</th>
                                        <th style="min-width:90px">Price Delta</th>
                                        <th style="min-width:180px">Linked Product<br><span class="fw-normal text-muted" style="font-size:.72rem">Inventory item to deduct</span></th>
                                        <th style="min-width:90px" class="text-center">Consume Stock?<br><span class="fw-normal text-muted" style="font-size:.72rem">On = uses real stock</span></th>
                                        <th style="min-width:100px">Linked Qty<br><span class="fw-normal text-muted" style="font-size:.72rem">Per modifier</span></th>
                                        <th style="min-width:110px">Linked Unit</th>
                                        <th style="min-width:70px" class="text-center">Default</th>
                                        <th style="min-width:70px">Sort</th>
                                        <th style="min-width:90px">Status</th>
                                        <th style="width: 4%"></th>
                                    </tr>
                                </thead>
                                <tbody>
                                @foreach($existingModifiers as $idx => $modifier)
                                    <tr>
                                        <td>
                                            <input type="hidden" name="modifiers[{{ $idx }}][id]" value="{{ $modifier['id'] ?? '' }}">
                                            <input type="hidden" name="modifiers[{{ $idx }}][_delete]" value="0" class="delete-flag">
                                            <input type="text" name="modifiers[{{ $idx }}][name]" class="form-control form-control-sm" maxlength="190" value="{{ $modifier['name'] ?? '' }}" placeholder="Extra Cheese">
                                        </td>
                                        <td>
                                            <input type="number" name="modifiers[{{ $idx }}][price_delta]" class="form-control form-control-sm" step="0.01" value="{{ $modifier['price_delta'] ?? 0 }}">
                                        </td>
                                        <td>
                                            <select name="modifiers[{{ $idx }}][linked_product_id]" class="form-select form-select-sm">
                                                <option value="">None</option>
                                                @foreach($products as $product)
                                                    <option value="{{ $product->id }}" @selected(($modifier['linked_product_id'] ?? '') == $product->id)>{{ $product->name }} ({{ $product->sku }})</option>
                                                @endforeach
                                            </select>
                                        </td>
                                        <td class="text-center">
                                            <input type="checkbox" name="modifiers[{{ $idx }}][consume_stock]" value="1" class="form-check-input consume-stock" @checked(!empty($modifier['consume_stock']))>
                                        </td>
                                        <td>
                                            <input type="number" name="modifiers[{{ $idx }}][linked_quantity]" class="form-control form-control-sm stock-field" step="0.0001" min="0.0001" value="{{ $modifier['linked_quantity'] ?? '' }}" placeholder="1">
                                        </td>
                                        <td>
                                            <select name="modifiers[{{ $idx }}][linked_unit_id]" class="form-select form-select-sm stock-field">
                                                <option value="">Product unit</option>
                                                @foreach($units as $unit)
                                                    <option value="{{ $unit->id }}" @selected(($modifier['linked_unit_id'] ?? '') == $unit->id)>{{ $unit->code }}</option>
                                                @endforeach
                                            </select>
                                            <div class="form-text stock-off-note" style="display:none">Price-only. No stock deducted.</div>
                                        </td>
                                        <td class="text-center">
                                            <input type="checkbox" name="modifiers[{{ $idx }}][is_default]" value="1" class="form-check-input" @checked(!empty($modifier['is_default']))>
                                        </td>
                                        <td>
                                            <input type="number" name="modifiers[{{ $idx }}][sort_order]" min="0" step="1" class="form-control form-control-sm" value="{{ $modifier['sort_order'] ?? $idx }}">
                                        </td>
                                        <td>
                                            <select name="modifiers[{{ $idx }}][status]" class="form-select form-select-sm">
                                                <option value="active" @selected(($modifier['status'] ?? 'active') === 'active')>Active</option>
                                                <option value="inactive" @selected(($modifier['status'] ?? '') === 'inactive')>Inactive</option>
                                            </select>
                                        </td>
                                        <td class="text-end">
                                            <button type="button" class="btn btn-sm btn-outline-danger remove-modifier-row">Remove</button>
                                        </td>
                                    </tr>
                                @endforeach
                                </tbody>
                            </table>
                        </div>
                    </div>
                    <div class="card-footer">
                        <button class="btn btn-primary">Save Modifier Group</button>
                    </div>
                </div>
            </form>
        </div>
    </div>
</div>

<template id="modifier-row-template">
    <tr>
        <td>
            <input type="hidden" name="modifiers[__INDEX__][id]" value="">
            <input type="hidden" name="modifiers[__INDEX__][_delete]" value="0" class="delete-flag">
            <input type="text" name="modifiers[__INDEX__][name]" class="form-control form-control-sm" maxlength="190" placeholder="Extra Cheese">
        </td>
        <td><input type="number" name="modifiers[__INDEX__][price_delta]" class="form-control form-control-sm" step="0.01" value="0"></td>
        <td>
            <select name="modifiers[__INDEX__][linked_product_id]" class="form-select form-select-sm">
                <option value="">None</option>
                @foreach($products as $product)
                    <option value="{{ $product->id }}">{{ $product->name }} ({{ $product->sku }})</option>
                @endforeach
            </select>
        </td>
        <td class="text-center"><input type="checkbox" name="modifiers[__INDEX__][consume_stock]" value="1" class="form-check-input consume-stock"></td>
        <td><input type="number" name="modifiers[__INDEX__][linked_quantity]" class="form-control form-control-sm stock-field" step="0.0001" min="0.0001" placeholder="1"></td>
        <td>
            <select name="modifiers[__INDEX__][linked_unit_id]" class="form-select form-select-sm stock-field">
                <option value="">Product unit</option>
                @foreach($units as $unit)
                    <option value="{{ $unit->id }}">{{ $unit->code }}</option>
                @endforeach
            </select>
            <div class="form-text stock-off-note" style="display:none">Price-only. No stock deducted.</div>
        </td>
        <td class="text-center"><input type="checkbox" name="modifiers[__INDEX__][is_default]" value="1" class="form-check-input"></td>
        <td><input type="number" name="modifiers[__INDEX__][sort_order]" min="0" step="1" class="form-control form-control-sm" value="0"></td>
        <td>
            <select name="modifiers[__INDEX__][status]" class="form-select form-select-sm">
                <option value="active">Active</option>
                <option value="inactive">Inactive</option>
            </select>
        </td>
        <td class="text-end"><button type="button" class="btn btn-sm btn-outline-danger remove-modifier-row">Remove</button></td>
    </tr>
</template>

@push('scripts')
<script>
document.addEventListener('DOMContentLoaded', function () {
    var tableBody = document.querySelector('#modifier-options-table tbody');
    var template = document.getElementById('modifier-row-template');
    var nextIndex = {{ count($existingModifiers) }};

    // MODIFIER-INVENTORY-1: mute Linked Qty/Unit unless Consume Stock is on.
    function syncStockFields(row) {
        var cb = row.querySelector('.consume-stock');
        if (!cb) return;
        var on = cb.checked;
        row.querySelectorAll('.stock-field').forEach(function (el) {
            el.disabled = !on;
            el.style.opacity = on ? '' : '0.5';
        });
        var note = row.querySelector('.stock-off-note');
        if (note) note.style.display = on ? 'none' : '';
    }

    function syncAll() {
        tableBody.querySelectorAll('tr').forEach(syncStockFields);
    }

    document.getElementById('add-modifier-row').addEventListener('click', function () {
        var html = template.innerHTML.replaceAll('__INDEX__', nextIndex++);
        tableBody.insertAdjacentHTML('beforeend', html);
        syncStockFields(tableBody.lastElementChild);
    });

    tableBody.addEventListener('change', function (event) {
        if (event.target.classList.contains('consume-stock')) {
            syncStockFields(event.target.closest('tr'));
        }
    });

    tableBody.addEventListener('click', function (event) {
        if (!event.target.classList.contains('remove-modifier-row')) return;
        var row = event.target.closest('tr');
        var idInput = row.querySelector('input[name$="[id]"]');
        var deleteFlag = row.querySelector('.delete-flag');

        if (idInput && idInput.value) {
            deleteFlag.value = '1';
            row.classList.add('d-none');
            return;
        }

        row.remove();
    });

    syncAll();
});
</script>
@endpush
@endsection
