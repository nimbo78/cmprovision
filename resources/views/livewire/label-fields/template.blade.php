              <div class="mb-4">
                  <label for="template" class="block text-fg text-sm font-bold mb-2">Label template:</label>
                  <textarea wrap="off" type="text" id="template" name="template" wire:model="template" class="h-48 cmp-field w-full font-mono"></textarea>
                  <small>Available variables<br>
                      <code>$netbox_serial</code> Ethernet MAC without separators, lowercase<br>
                      <code>$serial</code> hardware serial · <code>$mac</code> Ethernet MAC · <code>$hostname</code> after the OS check<br>
                      <code>$provisionboard</code> switch and port or jumpers · <code>$switch</code> · <code>$port</code>
                  </small><br>
                  @error('template') <span class="text-neg">{{ $message }}</span>@enderror
              </div>
