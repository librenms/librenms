<?php

$eqptHolderActualType = SnmpQuery::cache()->get('ASAM-EQUIP-MIB::eqptHolderActualType.17')->value();
echo 'ISAM Slot/Port Mapping for ' . $eqptHolderActualType . '';

//Typ to prodcut name
$eqptHolderTable = [
    'NFXS-B' => 'Shelf: ISAM 7330',
    'NFXR-A' => 'Shelf: ISAM 7356',
    'NFXS-D' => 'Shelf: ISAM 7360 (FX-16)',
    'NFXS-E' => 'Shelf: ISAM 7360 (FX-8)',
    'NFXS-F' => 'Shelf: ISAM 7360 (FX-4)',
    'CFXR-A' => 'Shelf: ISAM 7362 (DF-16GW)',
    'CFXS-C' => 'Shelf: ISAM 7362 (SF-8GW)',
];

/** @var LibreNMS\OS\NokiaIsam $os */
$slotTable = $os->slotNames();
$pre_cache['nokiaIsamSlot'] = SnmpQuery::walk('ASAM-EQUIP-MIB::eqptBoardContainerId')->table(1);
SnmpQuery::walk('ASAM-EQUIP-MIB::eqptBoardIfSlotId')->table(1, $pre_cache['nokiaIsamSlot']);
foreach ($pre_cache['nokiaIsamSlot'] as $slotId => $slot) {
    $pre_cache['nokiaIsamSlot'][$slotId] = $slotTable[$slotId] ?? $slotId;
    $pre_cache['nokiaProductName'] = $eqptHolderTable[$eqptHolderActualType] ?? 'Shelf:';
    if (isset($slot['ASAM-EQUIP-MIB::eqptBoardContainerId'])) {
        $rack = $slot['ASAM-EQUIP-MIB::eqptBoardContainerId'] >> 4; // holder id: rack << 4 | shelf
        $pre_cache['nokiaIsamBoardGroup'][$slotId] = $rack > 1 ? "Remote Shelf: $rack" : $pre_cache['nokiaProductName'];
    } else {
        $pre_cache['nokiaIsamBoardGroup'][$slotId] = ''; // no holder id
    }
}

// SFP cages: index as before, CLI name in descr, entPhysicalIndex = slot * 10000 + cage (yaml has no arithmetic)
$positionBased = $os->isPositionBased();
for ($cage = 0; $cage <= 0x7FF; $cage++) {
    $pre_cache['nokiaIsamCageIndex'][$cage] = $cage > 0x100 && $cage <= 0x1FF ? 'xfp:' . ($cage & 0xFF) : $cage;
    $pre_cache['nokiaIsamCage'][$cage] = $positionBased ? LibreNMS\OS\NokiaIsam::cageName($cage) : $pre_cache['nokiaIsamCageIndex'][$cage];
    $pre_cache['nokiaIsamCageEntity'][$cage] = sprintf('%04d', $cage);
}
