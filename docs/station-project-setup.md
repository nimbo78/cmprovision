> **Language / Язык:** [English](station-project-setup.md) | [Русский](ru/station-project-setup.md)

# Provision another cmprovision station

cmprovision can configure a new station while writing the generic cmprovision Lite image.
The project supplies Linux access and optional management Wi-Fi; the shared image stays unchanged.
This feature requires a rebuilt image with **station setup schema 1**, the 64-bit utility OS, and
eMMC/SD with an ext4 root on partition 2. The previously tested `2.24.0~dev2` image predates this support.
This page describes the **cmprovision station image — access and Wi-Fi** profile. For ordinary compatible OS images, see [installed OS SSH access](image-access.md).

## Prepare the project

1. Upload a compatible station image and wait until its checksums are ready.
2. Create a project, select that image and turn on **Verify that image was written correctly**.
   Select **Check the OS after the first boot** to reboot and check the new station automatically.
   Splitting the image is optional. Keep EEPROM changes disabled unless the maintenance operation needs them.
3. Enable **Configure installed OS access**, select **cmprovision station image — access and Wi-Fi**, and enter its Linux administrator name and host name.
   The default `cmprovision-{serial}` gives each station a different name; `{serial}` expands to its full serial.
4. Set an initial password, add public SSH keys, or use both. Turn on **Enable SSH** for remote access.
   With password login disabled, at least one public key and SSH are required; the administrator then uses
   passwordless sudo. With a password, the image's normal sudo policy remains in place.
5. Optionally configure management Wi-Fi: SSID, WPA2/WPA3 security, password, country and hidden-network flag.
   When editing, an empty password field retains the saved value. A changed SSID requires its own password.
   No saved password or Linux password hash is returned to the form.
6. Save, confirming your web-account password. Activate the project only after checking which devices can
   enter network boot. For an existing station, first make and verify an off-device backup; see
   [image acceptance and station reimaging](../image/README.md#first-hardware-test-on-an-isolated-stand).
7. Start the intended device in the 64-bit utility OS. The run verifies the image before **Configuring the
   station**, then continues the project's remaining post-install steps and optional OS check.

The new station keeps DHCP/TFTP and USB boot masked. Connect through the configured management path,
create a **separate web account** at `/setup` with the code from its physical display,
then use [Configure station role](operations.md#addresses-routes-and-the-provisioning-network).
For headless stations, select **First web administrator in browser** in the project before flashing. After delivery, open the device card on the source station, select **Open setup code** and confirm your web password. Copy it within 12 hours. This option requires a station image with browser setup. [First sign-in and console recovery](station-setup.md#before-opening-the-wizard)
The Linux password does not create or change a web account. Without Wi-Fi setup, the image keeps its
normal Ethernet management behavior; with Wi-Fi, a DHCP profile for the CM4's provisioning port `eth0`
excludes its default routes and DNS, leaving management to Wi-Fi.
Wi-Fi setup enables the radio once after NetworkManager starts. Later boots retain the operator's radio setting.

## Delivery and failures

Project settings are encrypted with the provisioner's application key. Linux passwords are hashed before
storage. Each run keeps an encrypted settings snapshot, so editing a project during a write does not change
the destination's credentials. Successful delivery clears that snapshot; expired runs are removed by the
queue and before preparing further runs. Backups containing the database and application key remain sensitive.

## Authorize the target

After verifying the written image, the target generates a temporary Ed25519 host key in RAM. Its physical HDMI console shows the run generation and the full OpenSSH SHA256 fingerprint. A local operator on the target can also read both values from `/run/cmprovision-enrollment/target` while setup is waiting.

The generation is a public identifier for this run. The utility OS uses a separate credential for diagnostics. An upgrade revokes the old diagnostics credential for recognized installed-OS setup runs.

The temporary SSH service listens on TCP 2224 with a restricted authorized key. Both keys live in RAM and the listener stops when setup ends. Credentials travel through SSH stdin. The shared image, shell script and HTTP response carry no project credentials.

Headless targets also need an independently verified fingerprint. **First web administrator in browser** makes the web setup code available on the source station after delivery. Use a fresh generation if the approved fingerprint was entered incorrectly.

Open a local administrator session or a trusted management SSH session **on the source provisioner**. Use the two values you read independently from the intended target.

```sh
sudo -u www-data /var/lib/cmprovision/artisan station-setup:authorize '<generation>' 'SHA256:<full fingerprint>'
```

Check the project, serial, MAC, storage CID and fingerprint, then confirm. The next matching target poll starts delivery. SSH verifies possession of the approved key before passing the settings to the image helper. Each target and run needs its own approval, including every device in a batch with **Configure installed OS access** enabled. Ordinary image writing and EEPROM-only USB Prep can proceed without enrollment.

A grant expires 12 hours after the run is prepared. A new generation or a changed target needs a new approval. Backups omit the temporary grants. Upgrading interrupts older unfinished access-setup runs, and the CM history retains their result. The target's own boot chain and the executable code that displays its fingerprint must be trusted. The existing network bootstrap fetches executable content over HTTP.

An identical request can be retried if its success response was lost. A partially applied setup accepts only
the same settings snapshot. If power fails before setup finishes, the image's first-boot coordinator refuses
to start application services with an incomplete configuration; repeat the image write. A failure is shown in
the post-install phase. Do not place credentials in a custom script to work around it.

If a target lost power during setup, run `sudo -u www-data /var/lib/cmprovision/artisan station-setup:cancel` on the source to list active generations. Run the command again with the exact generation as its argument to retire that run. It retains the CM history and revokes further delivery. Stop any previous write on the physical board before starting a fresh run.

## Validation status

The hardware results below predate per-run fingerprint authorization.

> [!NOTE]
> Hardware acceptance of the `2.30.2` image found a missing update-recovery dispatcher on first boot.
> On an affected installation, run `sudo python3 -I /usr/lib/cmprovision/station-updates.py --initialize`,
> then `sudo systemctl restart cmprovision-updates-recover.service` and check failed units again.
> New builds initialize recovery after package installation and reject an absent, insecure or outdated dispatcher.

The implementation is tested with encrypted database records, Livewire forms, a real loopback OpenSSH server,
the NetworkManager keyfile parser and account configuration on a disposable copy of the real arm64 image under QEMU.
A complete CM4 hardware run passed image verification, automatic management Wi-Fi association, password and public-key
SSH login, real sudo elevation and a cold PoE boot. Existing station data and settings were restored from a verified
off-device backup. The physical panel rendered all five pages and KEY2 worked. Remaining controls,
Classic/Dark appearance and Raspberry Pi Imager customization remain pending acceptance.
