# Prepare a station-bound CM4 boot image

Use a verified 64-bit Utility OS that includes the `spki-v1` transport. The command creates a new set of CM4 USB boot files. It checks the source inventory, inspects the actual initramfs for the pinned client and reads back the files from the finished FAT image. The published Utility OS 2026.12 predates this capability.

## Select the station identity

From a trusted SSH session or the station console, enable the dedicated module endpoint. Use the address assigned to this station on the provisioning network. Primary stations normally use `172.20.0.1`, secondary stations `172.20.0.2`.

```sh
sudo cmprovision-module-https enable --address 172.20.0.1
sudo cmprovision-module-https show
```

Copy the HTTPS origin and public-key pin printed by the command. The listener serves module setup, reports, image ranges and provisioning helpers on port 8444. To choose another free port, pass `--port` to `enable`. To stop serving modules, run `sudo cmprovision-module-https disable`. Re-enabling the listener reuses its key.

The station keeps the module endpoint key in `/etc/cmprovision-module-https/identity/`. To retain existing board pins after reinstalling this same station, keep an encrypted operator copy of this directory and restore its root ownership and private-key permissions. If the key is lost, build a profile for the replacement key and re-enroll the affected boards.

If you run your own module endpoint, read its TLS leaf certificate over a previously trusted management connection or local console and compute its public-key pin.

```sh
openssl x509 -in station-provisioning.pem -pubkey -noout |
  openssl pkey -pubin -outform DER |
  openssl dgst -sha256 -binary |
  openssl base64 -A
```

Prefix the result with `sha256//`. This is a digest of the DER SubjectPublicKeyInfo. Reissuing the certificate with the same public key preserves the pin. Changing the key calls for a new enrolled image.

## Build and check the profile

Create the output under a directory you own with write access restricted to its owner. Choose a new output directory for each generation. Use the actual address and verified public pin of the provisioning endpoint.

```sh
install -d -m 0700 "$HOME/cm4-boot"
cmprovision-secure-boot-image \
  --utility bundled-modern \
  --origin https://172.20.0.1:8444 \
  --spki 'sha256//REPLACE_WITH_THE_BASE64_PUBLIC_KEY_DIGEST' \
  --output "$HOME/cm4-boot/generation-1"
```

Use `managed:<version>` to select an installed independently signed Utility OS. Reading its root-owned release receipt may require `sudo`; in that case select an output parent owned by root. The command checks the signed receipt and the installed file inventory. The source boot directory stays available for other profiles. The generated directory contains `bootfiles.bin`, `config.txt` and `boot.img`. It contains no station private key.

## Establish trust on the board

Introduce the boot files through a physically trusted USB connection or verify the site signature in the CM4 bootloader on network boot. An ordinary unsigned TFTP boot cannot establish the authenticity of pins delivered by that same network. For Raspberry Pi HTTP boot, the site signing key signs the final `boot.img`. Its public key belongs in the board's trusted EEPROM configuration. Use the site's enrollment and recovery procedure before selecting that mode on hardware. [Raspberry Pi HTTP boot and key enrollment](https://www.raspberrypi.com/documentation/computers/raspberry-pi.html#http-boot)

### Physically connected CM4

Use a primary station with USB boot allowed in its role. Finish any USB Prep session and temporarily stop the regular rpiboot service to free the cable. Put the intended board in USB device boot mode and connect it to the station over a trusted USB cable. Run `sudo rpiboot -d "$HOME/cm4-boot/generation-1"` from the account that prepared the image. Keep the module's provisioning Ethernet connected for its HTTPS requests. This option applies the trust profile to this boot.

### Signed Ethernet boot

Use a CM4 bootloader from 10 March 2022 or newer. Prepare the final station-specific `boot.img`, then take it to the fleet signing system. Use the site's 2048-bit RSA key there and verify the result with its public key.

```sh
rpi-eeprom-digest -i boot.img -k site-signing.pem -o boot.sig
rpi-eeprom-digest -i boot.img -k site-public.pem -v boot.sig
```

Serve the verified `boot.img` and `boot.sig` together in a fresh directory on the provisioning HTTP server. For example, files served under `/uploads/cm4-boot/generation-1/` on the primary station correspond to `HTTP_HOST=172.20.0.1` and `HTTP_PATH=uploads/cm4-boot/generation-1` in the board's EEPROM. The public-key pin in the signed image protects subsequent module requests over HTTPS.

Enroll the site's **public** key in the CM4 EEPROM using the site's trusted USB procedure. Choose eMMC first, followed by signed network boot (`BOOT_ORDER=0xf71`), where the board should start from a completed installation. An empty eMMC then reaches signed HTTP boot. Mode 2 selects unsigned TFTP, so omit it from the enrolled configuration. A stock EEPROM update can remove the enrolled public key. Preserve the enrollment when planning a bootloader update. The station-side image builder only produces files. [Raspberry Pi HTTP boot configuration](https://www.raspberrypi.com/documentation/computers/raspberry-pi.html#http-boot)

## Plan recovery and access to the provisioning network

If the connection drops while Utility OS is running, it can continue downloading the current image by byte range. After a board restarts mid-write, the next enrolled run executes the project's pre-install scripts again and writes the image from the beginning. Make any project pre-install scripts safe to repeat. A progress report alone cannot verify the blocks on the restarted board.

The public-key pin lets the board authenticate the station. Restrict access to the provisioning network to trusted devices. If untrusted peers can join, disable fleet ownership marks by setting their boot count to zero. To authenticate the board before applying first-boot settings, use the separate target enrollment procedure where available.

Changing the HTTP directory alone leaves earlier images signed by the same site key valid. For a compromised endpoint key, use your trusted recovery procedure to replace the board's trusted boot key or enforce a minimum trusted boot generation. With eMMC first, the bootloader starts the installed system before trying network boot. Verifying every startup requires a separate hardware Secure Boot policy.
