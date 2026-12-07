# Prepare a station-bound CM4 boot image

Use a verified 64-bit Utility OS that includes the `spki-v1` transport. The command creates a new set of CM4 USB boot files. It checks the source inventory, inspects the actual initramfs for the pinned client and reads back the files from the finished FAT image. The published Utility OS 2026.12 predates this capability.

## Select the station identity

Use the HTTPS provisioning endpoint configured for the stand. Read its TLS leaf certificate via a previously trusted management connection or local console. Compute the public-key pin from that certificate.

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
  --origin https://provisioning.example:8444 \
  --spki 'sha256//REPLACE_WITH_THE_BASE64_PUBLIC_KEY_DIGEST' \
  --output "$HOME/cm4-boot/generation-1"
```

Use `managed:<version>` to select an installed independently signed Utility OS. Reading its root-owned release receipt may require `sudo`; in that case select an output parent owned by root. The command checks the signed receipt and the installed file inventory. The source boot directory stays available for other profiles. The generated directory contains `bootfiles.bin`, `config.txt` and `boot.img`. It contains no station private key.

## Establish trust on the board

Introduce the boot files through a physically trusted USB connection or verify the site signature in the CM4 bootloader on network boot. An ordinary unsigned TFTP boot cannot establish the authenticity of pins delivered by that same network. For Raspberry Pi HTTP boot, the site signing key signs the final `boot.img`. Its public key belongs in the board's trusted EEPROM configuration. Use the site's enrollment and recovery procedure before selecting that mode on hardware. [Raspberry Pi HTTP boot and key enrollment](https://www.raspberrypi.com/documentation/computers/raspberry-pi.html#http-boot)
