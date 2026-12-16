<?php

namespace Tests\Support;

/** A 64-bit OS and leftover 32-bit files from an older package. */
trait UtilityOsTree
{
    protected string $tree;

    protected function makeTree(): void
    {
        $this->tree = sys_get_temp_dir().'/uos-tree-'.bin2hex(random_bytes(4));
        mkdir($this->tree.'/etc', 0755, true);
        $this->osDir('scriptexecute', "version=legacy\nbits=32\nkernel=Linux 5.4\nbuilt=2022-11\n");
        $this->osDir('scriptexecute64', "version=2026.10\nbits=64\nkernel=Linux 6.18.50 (raspberrypi/linux stable_20260911)\nbuilt=2026-10-17\n");
        symlink('../scriptexecute64', $this->tree.'/etc/boot');
        file_put_contents($this->tree.'/etc/dnsmasq.conf', "port=0\nenable-tftp\ntftp-root={$this->tree}/etc/boot\n");
        config(['cmprovision.boot_root' => $this->tree, 'cmprovision.boot_link' => $this->tree.'/etc/boot',
                'cmprovision.dnsmasq_conf' => $this->tree.'/etc/dnsmasq.conf']);
        $this->beforeApplicationDestroyed(fn () => exec('rm -rf '.escapeshellarg($this->tree)));
    }

    protected function osDir(string $dir, string $manifestLines): void
    {
        @mkdir($this->tree.'/'.$dir);
        $inventory = "# cmprovision utility OS\n".$manifestLines;
        foreach (['kernel8.img', 'cmdline.txt', 'config.txt', 'scriptexecute.img', 'start4.elf', 'fixup4.dat',
                  'bcm2711-rpi-cm4.dtb', 'bcm2711-rpi-4-b.dtb', 'bcm2711-rpi-400.dtb',
                  'overlays/dwc2.dtbo', 'overlays/spi-gpio40-45.dtbo', 'usb/boot.img', 'usb/config.txt', 'usb/bootfiles.bin'] as $name) {
            $file = $this->tree.'/'.$dir.'/'.$name;
            if (!is_dir(dirname($file))) mkdir(dirname($file));
            $data = $name === 'kernel8.img' ? 'kernel of '.$dir : $name;
            file_put_contents($file, $data);
            $inventory .= 'file='.hash('sha256', $data).' '.strlen($data).' '.$name."\n";
        }
        file_put_contents($this->tree.'/'.$dir.'/MANIFEST', $inventory);
    }
}
