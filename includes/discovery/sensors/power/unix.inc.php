<?php

/**
 * unix.inc.php
 *
 * LibreNMS power sensor discovery module for UNIX based OS
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 *
 * @link       https://www.librenms.org
 */

use LibreNMS\Util\Oid;

/*
 * AMD GPU power, via the 'amdgpu' SNMP extend script.
 *
 * The net-snmp lmSensors module maps only the temperature, fan and voltage
 * features of libsensors, so GPU watts are given no index at all and cannot
 * reach LM-SENSORS-MIB. The extend script reads them from sysfs.
 *
 * One block per card: an identifier line that names the metrics it carries,
 * followed by those metrics, one bare number per line and in the order named,
 * so that each sensor OID resolves to a value the poller reads directly:
 *
 *     0000:c7:00.0 power1_average,power1_input,freq1_input AMD Radeon 780M
 *     30215000       microwatts
 *     40067000       microwatts
 *     2700000000     hertz, discovered by the frequency class
 *
 * The product name is optional. Reading the metric names rather than assuming
 * them keeps a metric added to the script from silently changing what every
 * line after it means here.
 *
 * An unreadable value arrives as U rather than being left out, so a stored
 * OID keeps pointing at the same metric between polls. On APUs the SMU may
 * decline power1_average while idle, so a card showing only Power is normal.
 */

// The amdgpu_ prefix is deliberate: sensors() includes every discovery
// module into one shared scope, so unprefixed locals would leak into
// the next sensor class.
$amdgpu_data = SnmpQuery::cache()->hideMib()->walk('NET-SNMP-EXTEND-MIB::nsExtendOutLine."amdgpu"')->table(3);

if (! empty($amdgpu_data)) {
    echo 'AMD GPU: ' . PHP_EOL;
    $amdgpu_data = array_shift($amdgpu_data); // drop the [amdgpu] level

    // metric name, as the identifier line spells it => description
    $amdgpu_power = [
        'power1_average' => 'Power (average)',
        'power1_input' => 'Power',
    ];

    // microwatts -> watts
    $amdgpu_divisor = 1000000;

    // The walk flattens every card into one numbered list, so the lines are
    // read as a stream: an identifier line opens a block, the lines after it
    // are the metrics it named, and the next identifier line ends it. Nothing
    // is counted, so a block cut short takes no value from its neighbour.
    $amdgpu_card = '';
    $amdgpu_group = '';
    $amdgpu_names = [];
    $amdgpu_position = 0;

    foreach ($amdgpu_data as $amdgpu_line_number => $amdgpu_line) {
        $amdgpu_text = trim((string) ($amdgpu_line['nsExtendOutLine'] ?? ''));
        [$amdgpu_pci, $amdgpu_metrics, $amdgpu_product] = array_pad(explode(' ', $amdgpu_text, 3), 3, '');

        if (preg_match('/^[0-9a-f]{4,}:[0-9a-f]{2}:[0-9a-f]{2}\.\d$/i', $amdgpu_pci)) {
            $amdgpu_card = $amdgpu_pci;
            $amdgpu_names = explode(',', $amdgpu_metrics);
            $amdgpu_position = 0;

            // The address stays in the group even when a name is known, so
            // two identical cards in one host remain distinguishable.
            $amdgpu_group = $amdgpu_product === ''
                ? 'GPU ' . $amdgpu_pci
                : $amdgpu_product . ' (' . $amdgpu_pci . ')';

            continue;
        }

        // A line holds the metric named in the same position, whether or not
        // this class discovers it: an unclaimed line still advances the block.
        $amdgpu_name = $amdgpu_names[$amdgpu_position] ?? '';
        $amdgpu_position++;
        $amdgpu_descr = $amdgpu_power[$amdgpu_name] ?? null;

        if ($amdgpu_descr === null) {
            continue;
        }

        // U where the driver could not read the value
        if (! is_numeric($amdgpu_text)) {
            continue;
        }

        $amdgpu_oid = Oid::of('NET-SNMP-EXTEND-MIB::nsExtendOutLine."amdgpu".' . $amdgpu_line_number)->toNumeric();
        discover_sensor(
            null,
            'power',
            $device,
            $amdgpu_oid,
            $amdgpu_card . '.' . $amdgpu_name,
            'amdgpu',
            $amdgpu_descr,
            $amdgpu_divisor,
            1,
            null,
            null,
            null,
            null,
            $amdgpu_text / $amdgpu_divisor,
            'snmp',
            null,
            null,
            null,
            $amdgpu_group
        );
    }
}
