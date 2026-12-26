<?php

use Wazza\SyncModelToCrm\Models\SmtcExternalKeyLookup;

it('can create a new `SmtcExternalKeyLookup` model record', function () {
    $data = [
        'object_id' => '123',
        'object_type' => 'order',
        'ext_provider' => 'hubspot',
        'ext_environment' => 'sandbox',
        'ext_object_id' => 'external-object-id',
        'ext_object_type' => 'deal',
    ];

    $model = SmtcExternalKeyLookup::create($data);

    expect($model)->toBeInstanceOf(SmtcExternalKeyLookup::class);
    expect($model->object_id)->toEqual($data['object_id']);
    expect($model->object_type)->toEqual($data['object_type']);
    expect($model->ext_provider)->toEqual($data['ext_provider']);
    expect($model->ext_environment)->toEqual($data['ext_environment']);
    expect($model->ext_object_id)->toEqual($data['ext_object_id']);
    expect($model->ext_object_type)->toEqual($data['ext_object_type']);
});

it('can mass assign data to the SmtcExternalKeyLookup model', function () {
    $data = [
        'object_id' => '123',
        'object_type' => 'order',
        'ext_provider' => 'hubspot',
        'ext_environment' => 'sandbox',
        'ext_object_id' => 'external-object-id',
        'ext_object_type' => 'deal',
        'unexpected_data' => 'unexpected', // This should not be assigned
    ];

    $model = new SmtcExternalKeyLookup($data);

    expect($model->object_id)->toEqual($data['object_id']);
    expect($model->object_type)->toEqual($data['object_type']);
    expect($model->ext_provider)->toEqual($data['ext_provider']);
    expect($model->ext_environment)->toEqual($data['ext_environment']);
    expect($model->ext_object_id)->toEqual($data['ext_object_id']);
    expect($model->ext_object_type)->toEqual($data['ext_object_type']);
    expect($model->isDirty('unexpected_data'))->toBeFalse(); // Check unexpected data is not assigned
});

it('can update the SmtcExternalKeyLookup model record', function () {
    $model = SmtcExternalKeyLookup::factory()->create();
    $newExtId = '10000001';

    $model->update([
        'ext_object_id' => $newExtId,
    ]);

    expect($model->ext_object_id)->toEqual($newExtId);
});

it('keeps the environments of a model apart', function () {
    $sandbox = SmtcExternalKeyLookup::viaObjectCreate('user', '1', 'hubspot', 'contact', '10', 'sandbox');
    $production = SmtcExternalKeyLookup::viaObjectCreate('user', '1', 'hubspot', 'contact', '20', 'production');

    expect($production->id)->not->toBe($sandbox->id);
    expect(SmtcExternalKeyLookup::viaObjectCreate('user', '1', 'hubspot', 'contact', '99', 'sandbox')->ext_object_id)->toBe('10');
    expect(SmtcExternalKeyLookup::viaForeign('hubspot', 'contact', '20')->id)->toBe($production->id);
    expect(SmtcExternalKeyLookup::viaObject('user', '1')->id)->toBe($sandbox->id);
});

it('updates an existing mapping', function () {
    SmtcExternalKeyLookup::updateKeyLookup('1', 'user', 'hubspot', 'sandbox', 'contact', '10');
    SmtcExternalKeyLookup::updateKeyLookup('1', 'user', 'hubspot', 'sandbox', 'contact', '11');
    expect(SmtcExternalKeyLookup::pluck('ext_object_id')->all())->toBe(['11']);
});
