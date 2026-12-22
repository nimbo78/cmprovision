> [English](operator-guide.md) · [Русский](ru/operator-guide.md)

# Operator guide

| What you have | Where to start | What you can do |
| --- | --- | --- |
| Provisioning station (`cmprovision4`) | Open the station's management address in a browser | Track a batch, locate a device, read its diagnostics or open a connected USB console |
| Front panel (`fpms-lite`) | Use the Waveshare joystick or tap the HyperPixel display on the station | Read progress, link and PoE, device details and station health |
| Standalone USB console (`cmprovision-console`) | Open the assigned HTTPS address or use an SSH tunnel to port 8443 | Connect a serial cable to a switch or another device, read its identity and send commands |

## Provisioning station

1. Sign in at the station's management address. Open **Dashboard** to check the active project and batch progress before connecting a module.
2. Go to **Ports** and select the physical switch port. Check the device name or MAC, link state and PoE. Open the device card from the port or find the device under **CMs**.
3. If a run stalls or fails, read its last reported step and the diagnostic message in the device card. Use **Settings → Services & logs** to check station services. [Provisioning workflow](operations.md#provisioning-workflow) · [Module diagnostics](module-diagnostics.md)
4. Open **Console** to use an attached USB serial adapter. The tab appears when the station sees an adapter and your account has console access. Follow [Connect to a cable](#connect-to-a-cable).

For a new station, see [Station setup](station-setup.md). For updates use **Settings → Updates**. [Update and recovery guide](updates.md)

## Front panel

- **HyperPixel 4.0 Touch** — tap **Ports**, then select a port on the map or in the list. **Port info** shows Ethernet and PoE. **Device details** opens hardware, run and diagnostics.
- **Waveshare** — use left and right on the joystick to switch pages. On **Ports**, **Devices** or **Errors**, use up and down to select an item and press the centre to open its card. **KEY2** goes back from the card.
- Open **Station** to see the management uplink and station health. Open **Overview** for the batch, **Devices** for individual progress and **Errors** for failures. [Panel controls and setup](fpms-display.md)

![HyperPixel port card with the device name, Ethernet speed, PoE and the Device details button](assets/guides/hyperpixel-port-device.png)

## Standalone USB console

Open the HTTPS address supplied by the administrator. For a Pi whose console is accessible through its Linux SSH service, run the following on your PC. Replace the example account and address with the ones for your Pi.

```sh
ssh -N -L 18443:127.0.0.1:8443 operator@192.0.2.20
```

Keep the SSH session open and go to [https://localhost:18443/console](https://localhost:18443/console). Verify the HTTPS certificate fingerprint against the one supplied by the administrator. Then sign in with your console web account. [Package installation and first administrator](serial-console.md#install-the-standalone-console-on-raspberry-pi-os)

## Connect to a cable

1. Plug the USB end into the station or Pi and the serial end into the target's **CONSOLE** port. Use the cable and voltage level specified for the target. [Cable and port details](serial-console.md)
2. In **Console**, choose the adapter by its USB path or label. **Last seen** helps identify the most recently observed device on that cable. Press **Connect**. If the device is quiet, press Enter in the terminal. Use **Port details** to select a known baud rate and framing when Auto cannot read the device.
3. At an authenticated device prompt, open **Port details → Read serial number**. **Last seen** displays the device hostname and **S/N** once the station has read it. On Huawei this is the equipment ESN. On Cisco it is the system serial number. [Commands and source fields](serial-console.md#read-the-device-serial-number)
4. Choose **Send file…** above the terminal to review and send a configuration. **Step through** lets you review the result of each line before continuing. **Disconnect** on the same toolbar releases the cable. The device controls its CLI login timeout. [File transfer modes](serial-console.md#send-a-configuration)

### Connect from an SSH client

Ask the administrator for the management address, the USB cable's assigned port, the allowed client IP and the SSH credentials or registered key. Compare the host-key fingerprint on the first connection. For example:

```sh
ssh -p 17701 console@192.0.2.20
```

The session opens the assigned cable. Sign in to the target if it asks for its own credentials. Close the client to release the cable. If the administrator enabled **Raw TCP** on a trusted network, use the same address and assigned port with the client's **Raw** mode. [Remote access and per-port idle timeout](serial-console.md#connect-from-a-pc-over-tcp)

| Symptom | Where to look |
| --- | --- |
| Adapter missing | Check the USB end on the station or Pi. If the adapter is still missing, ask the administrator to check USB host mode and whether the OS sees it. |
| Port in use | Close the other web, SSH, Raw TCP or local console session using the same cable. |
| Waiting for data or unreadable text | Verify the cable and target console port. Set the baud rate and framing in **Port details**. |
| Hostname or serial looks old | Connect to the currently attached device, get its prompt and read its serial again. **Last seen** reports an observation from the cable. |
| SSH connection rejected | Check the assigned management address, protocol, port, allowed source IP and credentials with the administrator. |
