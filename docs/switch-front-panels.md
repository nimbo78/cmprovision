> **Language / Язык:** [English](switch-front-panels.md) | [Русский](ru/switch-front-panels.md)

# Switch front panels

The **Ports** page can draw a switch's Ethernet connectors in their physical positions, seen from the front.
It selects a verified panel automatically from the model reported by the switch. No setting is needed.

The schematic preserves port order and spacing between banks. On narrow screens, use the range buttons on
48-port Huawei panels to switch between banks. Scroll sideways if a bank is wider than the screen.
Port colours, filters, selection, Identify and PoE controls work as before.
Console, USB and power connectors are not drawn as network ports.

The header keeps the switch name, model, address and serial number visible when available. Expand the chevron
to see the MAC address, software, patch and health readings. Each switch keeps its own expanded state during polling.

## Read PoE on a 1.44-inch Waveshare

An amber border marks each port supplying power, even when the Ethernet link
is down. The extra outer border follows the joystick selection. The dot next
to the switch name shows whether the switch answers polls.

The port fill shows the module's progress. Blue means **Writing**, teal means
**Verifying**, and green means **Done**. The web interface, HDMI and HyperPixel
use the same colours. Both active phases count towards **Running**.

Select a port in **Ports**. The left side shows the Ethernet link. The right side
shows **PoE ON** when the switch supplies power, with watts when measured.
**IDLE** means the port is waiting for a powered device. **OFF** means PoE is
disabled. **FAULT** and **TEST** are switch reports. **?** means no reading.
Older reports can show watts alone. Optical, stack and management sockets on the
verified Huawei panels have no PoE label.

## Trace a switch link

The short label (for example **SW03**) follows the saved switch, even when the panels change order.
Hover over a linked port or focus it with the keyboard to read the full neighbour name and interface.
Select the port or the matching link above the panels to bring the two switches together. Both sockets are
highlighted. A line joins them when it can be drawn without crossing other sockets. Select either endpoint
to inspect that port. **Show both ports** returns to the relevant ranges and **All switches** restores the overview.

A trace requires both live switches to identify one another and the ports to match unambiguously.
An arrow alone indicates a neighbour without a confirmed remote socket.

When a switch stops answering, **Ports** shows one line with its name, model and chassis serial when known, and
**Offline**. A configured switch that has never answered appears under its address. Port counts and filters cover
only the switches that are reporting. The page shows a batch verdict once all switches answer. A successful poll
restores the panel and its contribution to the counts automatically.

## Verified panels

| Model | Downlinks | Uplinks |
| --- | --- | --- |
| Cisco WS-C2960CX-8PC-L / WS-C2960CX-8TC-L | Two banks of four RJ45 ports; odd numbers above even numbers | RJ45 9 and 10, then SFP slots 1 and 2, in one row aligned with the lower RJ45 row |
| Cisco C9200L-24P/24T-4G/4X | Two banks of twelve RJ45 ports; odd numbers above even numbers | Four SFP (4G) or SFP+ (4X) slots in one lower row |
| Cisco C9200L-48P/48T-4G/4X | Four banks of twelve RJ45 ports; odd numbers above even numbers | Four SFP (4G) or SFP+ (4X) slots in one lower row |
| Huawei CloudEngine S5735I-S8U4XN-V2 | Bottom row, eight 1G RJ45 ports numbered left to right with a gap between GE4 and GE5 | Top row, four equally spaced 10G SFP+ cages. Cage 1 aligns with GE3 and cage 4 with GE8 |
| Huawei CloudEngine S5731-S48P4X | Four banks of twelve 1G RJ45 ports. Top row 2, 4, …, 48. Bottom row 1, 3, …, 47 | SFP+ 2 and 4 above 1 and 3, followed by MGMT when reported |
| Huawei CloudEngine S5735-S48P4XE-V2 | Four banks of twelve 1G RJ45 ports. Top row 1, 3, …, 47. Bottom row 2, 4, …, 48 | SFP+ 1 and 3 above 2 and 4. Separate STACK pair on the right, 5 above 6 |
| MikroTik CRS309-1G-8S+IN | Eight SFP+ slots in one row, followed by `ether1` on the right | All nine interfaces are switched; `ether1` accepts PoE power input and does not supply PoE |

On the 2960CX, the case calls the SFP slots **1** and **2**, while IOS calls those interfaces **Gi0/11** and **Gi0/12**.
The panel uses the case's numbers. The tooltip and port details retain the full interface name; selecting a port or
operating its PoE always uses its original switch ID and SNMP interface index.

Read the arrows on the front panel. The first pair is **1 ▼ ▲ 2** on the S5731-S48P4X and **1 ▲ ▼ 2** on the S5735-S48P4XE-V2. HDMI splits the four copper banks into two tiers, with ports 1–24 above 25–48. The Waveshare shortens the VRP prefixes to `GE` and `XGE` so the port number remains visible. Selection keeps the full interface name and SNMP index.

On the S5731-S48P4X, **M** identifies the dedicated Ethernet management port `MEth0/0/1` when reported. The [S5735-S48P4XE-V2 hardware specifications](https://info.support.huawei.com/info-finder/vue/search-center/en/enterprise/Switches/98012053-pid-C00000015200/speccenter) list a serial RJ45 console and no Ethernet management jack. The physical map excludes `MEth0/0/0` even when SNMP reports a connector.

On the S5735-S48P4XE-V2, the [front panel photo](https://shop.nag.ru/product/60640.s5735-s48p4xe-v2) shows **STACK** to the right of SFP+ 1–4. [Huawei lists two dedicated 12GE stack ports](https://e.huawei.com/marketingcloud/pep/asset/20000001/Material/54be9fa172244ff4a378840337b4efe1/M3T1A590N1170754648295784698/Huawei%20CloudEngine%20S5735-S-V2%20Series%20Switches%20Datasheet.pdf#page=3). YunShan reports them as `10GE1/0/5` and `10GE1/0/6`. On this exact model, the map accepts those names with `ifType=other(1)` and `ifConnectorPresent=true`. The two physical ports bring the total to 54. Logical `Stack-Port` interfaces stay hidden. Older snapshots that omit the pair still show 52 ports.

On the S5735-S48P4XE-V2 with V600R022C10SPC500, SNMP reported links, learned addresses and power supply states but no per-port PoE readings. On V600R025C00SPC500 with SPH180, SNMPv3 reported power in milliwatts and the administrative setting for all 48 copper ports. The write check on an idle port retained its enabled state. Allow the PoE controller to start after a reboot. If readings are missing, check `display poe power` on the console. An unknown reading does not mean the port is off.

The S5731 supplies the remaining PoE capacity and current draw separately. The displayed budget is their sum.

The web, HDMI, HyperPixel and 1.44-inch Waveshare maps show the S5735I-S8U4XN-V2 on its side, rotated 90° counterclockwise from its upright mounting position. On the Waveshare, moving the joystick selects a socket and shows its full interface name below the map.
The chassis reports the S5735I family. Its main board supplies the exact model, and cmprovision matches their
serials. The panel requires all eight `GE1/0/1–8` and all four `10GE1/0/1–4` interfaces, including empty cages.
On V600R022C10SPC500 with patch V600R022SPH180, our switch supplied power but returned no PoE readings through SNMP.
Use `display poe power-state interface GE1/0/8` in the console to check that port.

References checked for these panels:

- [Cisco Catalyst 3560-CX and 2960-CX product overview](https://www.cisco.com/c/en/us/td/docs/switches/lan/catalyst2960cx_3650cx/hardware/installation/guide/b_2960cx-3560cx_hig/product_overview.pdf), Front Panel, Figure 1.
- [Cisco compact switch data sheet](https://www.cisco.com/c/en/us/products/collateral/switches/catalyst-3560-cx-series-switches/datasheet-c78-733229.html), Figure 1 and the 2960-CX model table.
- [Cisco Catalyst 9200 hardware installation guide](https://www.cisco.com/c/en/us/td/docs/switches/lan/catalyst9200/hardware/install/b-c9200-hig.pdf), Front Panel Components and Uplink Ports.
- [MikroTik CRS309 product sheet](https://cdn.mikrotik.com/web-assets/product_files/CRS309-1G-8SplusIN_200133.pdf), front view on page 1, and [user manual](https://help.mikrotik.com/docs/spaces/UM/pages/17956906/CRS309-1G-8S%20IN).
- [Huawei Hardware Center, S5735I-S8U4XN-V2, part 98012066](https://info.support.huawei.com/info-finder/vue/mbTool/en/enterprise/hardwarecenter?partNum=98012066&productModel=S5735I-S8U4XN-V2).
- [Huawei Hardware Center, S5731-S48P4X](https://info.support.huawei.com/info-finder/vue/mbTool/en/enterprise/hardwarecenter?partNum=02353AJH&productModel=S5731-S48P4X) and [front panel, page 12](https://compwire.com.br/wp-content/uploads/2023/01/Apresentacao_ATA-UNIOESTE.pdf#page=12).
- [Huawei Hardware Center, S5735-S48P4XE-V2](https://info.support.huawei.com/info-finder/vue/search-center/en/enterprise/Switches/S5735S48P4XEV2-pid-C00000015200/hardwarecenter) and [front panel, figure 4-165](https://ocrl.com.ar/web/content/120661?download=true#page=1).

## Automatic port order

**Automatic port order** means the model has no verified panel, or the reported interfaces do not match one completely.
This includes incomplete SNMP polls, additional interfaces, stacks with multiple members, and unsupported model variants.
Every reported port is still shown using the existing grouping by PoE and connector type. The page does not invent missing
ports or silently hide extra ones.

A similar model name alone is insufficient. In particular, reduced SNMP test fixtures are not hardware specifications.
Other Huawei and Cisco Business models retain automatic ordering until their particular panel and numbering are verified.
CBS350-8P-2G has copper/SFP combo connectors: drawing both physical connectors as separate ports would incorrectly
duplicate one logical interface. Automatic mode retains the existing connector detection.

New verified models belong in `app/Support/SwitchFrontPanel.php`, with a manufacturer reference and tests for the complete
port set, printed numbering and unchanged interface keys.
