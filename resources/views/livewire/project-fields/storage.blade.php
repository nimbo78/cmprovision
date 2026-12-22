              <div class="mb-4">
                  <label for="project-device" class="block text-fg text-sm font-bold mb-2">Target board</label>
                  <select id="project-device" wire:model.live="device" class="cmp-field w-full">
                      <option value="cm4">CM4 / Pi 4</option>
                      <option value="cm5">CM5 with eMMC · Network boot (experimental)</option>
                  </select>
                  @error('device') <span class="text-neg">{{ $message }}</span>@enderror
                  @if ($device === 'cm5')
                      <p class="text-sm text-fg-muted mt-2">Requires a CM5-capable Utility OS and network boot already enabled. Use a Pi 5 compatible image. USB prep, CM5 Lite and EEPROM changes are unavailable.</p>
                  @endif
              </div>
              <div class="mb-4">
                  <label for="storage" class="block text-fg text-sm font-bold mb-2">Destination storage device:</label>
                  <input type="text" id="storage" name="storage" wire:model="storage" class="cmp-field w-full" @readonly($device === 'cm5')>
                  @error('storage') <span class="text-neg">{{ $message }}</span>@enderror
              </div>
