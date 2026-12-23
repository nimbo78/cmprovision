"""Present Pillow frames on a dedicated external KMS output."""

import ctypes
from contextlib import contextmanager
import errno
import os
from pathlib import Path
import select
import time


DRM_SYS = Path('/sys/class/drm')
ACTIVE_VT = Path('/sys/class/tty/tty0/active')


# Prefixes of the libdrm mode-setting structs in xf86drmMode.h. The unused
# trailing fields stay in the libdrm allocation, which its paired function frees.
class _ConnectorMode(ctypes.Structure):
    _fields_ = [('connector_id', ctypes.c_uint32), ('encoder_id', ctypes.c_uint32)]


class _EncoderMode(ctypes.Structure):
    _fields_ = [('encoder_id', ctypes.c_uint32), ('encoder_type', ctypes.c_uint32), ('crtc_id', ctypes.c_uint32)]


class _CrtcMode(ctypes.Structure):
    _fields_ = [('crtc_id', ctypes.c_uint32), ('buffer_id', ctypes.c_uint32),
                ('x', ctypes.c_uint32), ('y', ctypes.c_uint32),
                ('width', ctypes.c_uint32), ('height', ctypes.c_uint32), ('mode_valid', ctypes.c_int)]


def _read_mode(get, free, record, fd, object_id):
    pointer = ctypes.POINTER(record)
    get.argtypes = [ctypes.c_int, ctypes.c_uint32]
    get.restype = pointer
    free.argtypes = [pointer]
    free.restype = None
    value = get(fd, object_id)
    if not value:
        return None
    try:
        return record.from_buffer_copy(value.contents)
    finally:
        free(value)


def connected_outputs(root):
    """External video connectors only. Prefer HDMI on initial selection."""
    for kind in ('HDMI-[AB]', 'DP', 'USB'):
        for connector in sorted(root.glob(f'card[0-9]*-{kind}-[0-9]*')):
            try:
                if (connector / 'status').read_text().strip() == 'connected':
                    yield connector
            except OSError:
                continue  # USB graphics adapters may disappear at any point.


def hdmi_resolution(root=DRM_SYS, devices=Path('/dev/dri')):
    """Read the current external scanout dimensions without probing or setting a mode."""
    try:
        drm = ctypes.CDLL('libdrm.so.2')
    except OSError:
        return None
    for connector in connected_outputs(root):
        try:
            if (connector / 'enabled').read_text().strip() != 'enabled':
                continue
            connector_id = int((connector / 'connector_id').read_text())
            with (devices / connector.name.split('-', 1)[0]).open('rb', buffering=0) as card:
                fd = card.fileno()
                route = _read_mode(drm.drmModeGetConnectorCurrent, drm.drmModeFreeConnector,
                                   _ConnectorMode, fd, connector_id)
                if route is None or not route.encoder_id:
                    continue
                encoder = _read_mode(drm.drmModeGetEncoder, drm.drmModeFreeEncoder,
                                     _EncoderMode, fd, route.encoder_id)
                if encoder is None or not encoder.crtc_id:
                    continue
                mode = _read_mode(drm.drmModeGetCrtc, drm.drmModeFreeCrtc, _CrtcMode, fd, encoder.crtc_id)
                if mode is not None and mode.mode_valid and mode.width and mode.height:
                    return mode.width, mode.height
        except (OSError, ValueError):
            continue  # a connector can disappear while reading its route
    return None


def _require_wallboard_vt():
    if ACTIVE_VT.read_text().strip() != 'tty8':
        raise OSError(errno.EAGAIN, 'The wallboard VT is inactive')


def _logical_size(width, height):
    if width <= 0 or height <= 0:
        raise OSError(errno.EINVAL, 'Invalid display mode')
    if width <= 2160 and height <= 900:
        return width, height
    if width * 900 > height * 2160:
        return 2160, max(1, height * 2160 // width)
    return max(1, width * 900 // height), 900


class _Master:
    def __init__(self):
        self.drm = ctypes.CDLL('libdrm.so.2', use_errno=True)
        for name in ('drmIsMaster', 'drmSetMaster', 'drmDropMaster'):
            method = getattr(self.drm, name)
            method.argtypes = [ctypes.c_int]
            method.restype = ctypes.c_int

    def drop(self, fd):
        result = self.drm.drmDropMaster(fd)
        if result:
            error = OSError(ctypes.get_errno() or abs(result), 'Cannot release DRM master')
            if self.drm.drmIsMaster(fd):
                # kms++ restores every saved CRTC in Card::~Card. Revoke this open
                # file if DROP_MASTER itself failed; leave its fd number safe to close.
                with open(os.devnull, 'rb', buffering=0) as inert:
                    os.dup2(inert.fileno(), fd, inheritable=False)
            raise error

    @contextmanager
    def hold(self, fd):
        # FPMS may be finishing its own flip on this card. No master is held while waiting.
        deadline = time.monotonic() + 0.075
        while True:
            ctypes.set_errno(0)
            result = self.drm.drmSetMaster(fd)
            if not result:
                break
            error = ctypes.get_errno() or abs(result)
            if error != errno.EBUSY or time.monotonic() >= deadline:
                raise OSError(error, 'Cannot acquire DRM master')
            time.sleep(0.004)
        try:
            yield
        finally:
            self.drop(fd)


def _copy_frame(image, fb):
    pixels = memoryview(image.tobytes('raw', 'BGRX'))
    target = fb.map(0)
    row_bytes = image.width * 4
    if fb.stride(0) == row_bytes:
        target.cast('B')[:] = pixels
        return
    # pykms returns a 2-D memoryview. With pitch padding only each individual
    # row is contiguous; casting the whole map raises TypeError.
    for row in range(image.height):
        offset = row * row_bytes
        target[row:row + 1].cast('B')[:row_bytes] = pixels[offset:offset + row_bytes]


class _HdmiOutput:
    def __init__(self, kms, master, card, connector, status):
        self.kms, self.master, self.card = kms, master, card
        self.connector, self.status = connector, status
        self.crtc = connector.get_current_crtc()
        self.mode_blob = None
        if self.crtc is None:
            if not hasattr(master.drm, 'drmModeCloseFB'):
                raise OSError(errno.ENOSYS, 'Cannot safely release a shared primary framebuffer')
            mode = connector.get_default_mode()
            if mode is None:
                raise OSError(errno.ENODEV, 'Display has no preferred mode')
            self.mode_blob = mode.to_blob(card)
            self.mode_id = self.mode_blob.id
        else:
            self.crtc.refresh_props()
            self.mode_id = self.crtc.get_prop_value('MODE_ID')
            self.crtc.refresh()
            if not self.crtc.mode_valid or not self.mode_id or not self._routed():
                raise OSError(errno.ENODEV, 'Display requires an active, dedicated CRTC')
            mode = self.crtc.mode
        self.native = (mode.hdisplay, mode.vdisplay)
        self.size = _logical_size(*self.native)
        self.buffers = [kms.DumbFramebuffer(card, *self.size, 'XR24') for _ in range(2)]
        self.front = None
        self.pending = False
        self.crtc, self.plane = self._select_output()

    def _connectors_on(self, crtc):
        routed = []
        for connector in self.card.connectors:
            connector.refresh_props()
            if connector.get_prop_value('CRTC_ID') == crtc.id:
                routed.append(connector.id)
        return routed

    def _routed(self):
        self.crtc.refresh_props()
        return (self.crtc.get_prop_value('ACTIVE')
                and self.crtc.get_prop_value('MODE_ID') == self.mode_id
                and self._connectors_on(self.crtc) == [self.connector.id])

    def _free_route(self, crtc):
        self.connector.refresh_props()
        crtc.refresh_props()
        return (not self.connector.get_prop_value('CRTC_ID')
                and not crtc.get_prop_value('ACTIVE') and not crtc.get_prop_value('MODE_ID')
                and not self._connectors_on(crtc)
                and not any(self._plane_state(p)[0] == crtc.id for p in crtc.possible_planes))

    @staticmethod
    def _plane_state(plane):
        plane.refresh_props()
        return plane.get_prop_value('CRTC_ID'), plane.get_prop_value('FB_ID')

    def _request(self, crtc, plane, fb, start_mode):
        request = self.kms.AtomicReq(self.card)
        if start_mode:
            request.add(self.connector, {'CRTC_ID': crtc.id})
            request.add(crtc, {'ACTIVE': 1, 'MODE_ID': self.mode_id})
        request.add_plane(plane, fb, crtc, dst=(0, 0, *self.native))
        return request

    def _select_output(self):
        start_mode = self.mode_blob is not None
        plane_type = self.kms.PlaneType.Primary if start_mode else self.kms.PlaneType.Overlay
        with self.master.hold(self.card.fd):
            _require_wallboard_vt()
            if self.status.read_text().strip() != 'connected':
                raise OSError(errno.ENODEV, 'Display was disconnected')
            candidates = self.connector.get_possible_crtcs() if start_mode else [self.crtc]
            for crtc in candidates:
                if not (self._free_route(crtc) if start_mode else self._routed()):
                    continue
                for plane in crtc.possible_planes:
                    if (plane.plane_type == plane_type and self.kms.PixelFormat.XRGB8888 in plane.formats
                            and self._plane_state(plane) == (0, 0)):
                        request = self._request(crtc, plane, self.buffers[0], start_mode)
                        if request.test(allow_modeset=start_mode) == 0:
                            return crtc, plane
        raise OSError(errno.ENOSPC, 'No free display pipeline capable of presenting this mode')

    def show(self, image):
        if self.card is None or image.mode != 'RGB' or image.size != self.size:
            raise OSError(errno.EINVAL, 'Display output is closed or frame geometry is invalid')
        if self.pending:
            raise OSError(errno.EBUSY, 'Previous display flip is unconfirmed')
        _require_wallboard_vt()
        back = 1 if self.front == 0 else 0
        try:
            _copy_frame(image, self.buffers[back])
            with self.master.hold(self.card.fd):
                start_mode = self.mode_blob is not None and self.front is None
                if (self.status.read_text().strip() != 'connected'
                        or not (self._free_route(self.crtc) if start_mode else self._routed())):
                    raise OSError(errno.ENODEV, 'Display connector or mode changed')
                owner = (0, 0) if self.front is None else (self.crtc.id, self.buffers[self.front].id)
                if self._plane_state(self.plane) != owner:
                    raise OSError(errno.EBUSY, 'Display plane changed owner')
                request = self._request(self.crtc, self.plane, self.buffers[back], start_mode)
                _require_wallboard_vt()
                token = self.buffers[back].id
                result = request.commit(token, allow_modeset=start_mode)
                if result:
                    raise OSError(-result if result < -1 else errno.EIO, 'Cannot present the display frame')
                self.front, self.pending = back, True
            # The synchronous ioctl would keep master through vblank and prevent a
            # simultaneous DPI update. Wait on this card FD after returning master.
            if not select.select([self.card.fd], [], [], 0.5)[0]:
                raise OSError(errno.ETIMEDOUT, 'Display page flip timed out')
            if not any(event.type == self.kms.DrmEventType.FLIP_COMPLETE and event.data == token
                       for event in self.card.read_events()):
                raise OSError(errno.EIO, 'Missing display page flip completion')
            self.pending = False
        except (RuntimeError, ValueError, BufferError) as error:
            raise OSError(errno.EIO, str(error)) from error

    def close(self):
        if self.card is None:
            return
        owned_primary = self.mode_blob is not None and self.front is not None
        try:
            if self.front is not None:
                with self.master.hold(self.card.fd):
                    owner = (self.crtc.id, self.buffers[self.front].id)
                    if self._routed() and self._plane_state(self.plane) == owner:
                        if owned_primary and any(self._plane_state(p)[0] == self.crtc.id
                                                 for p in self.crtc.possible_planes if p.id != self.plane.id):
                            return
                        request = self.kms.AtomicReq(self.card)
                        request.add(self.plane, {'FB_ID': 0, 'CRTC_ID': 0})
                        if owned_primary:
                            request.add(self.connector, {'CRTC_ID': 0})
                            request.add(self.crtc, {'ACTIVE': 0, 'MODE_ID': 0})
                        if request.commit_sync(allow_modeset=owned_primary) != 0:
                            raise OSError(errno.EIO, 'Cannot release the display output')
                        owned_primary = False
        except (RuntimeError, ValueError) as error:
            raise OSError(errno.EIO, str(error)) from error
        finally:
            if owned_primary:
                # RMFB on a primary plane can disable the whole CRTC. A peer that
                # took over our route keeps scanning out until it replaces our FB.
                for fb in self.buffers:
                    self.master.drm.drmModeCloseFB(self.card.fd, fb.id)
            self.front = None
            self.buffers.clear()
            self.mode_blob = None
            self.plane = self.crtc = self.connector = self.card = None


def open_output():
    """Open an external display for tty8; callers can retry after an OSError."""
    _require_wallboard_vt()
    import pykms as kms

    master = _Master()
    error_number, reason = errno.ENODEV, 'No connected external display'
    for output in connected_outputs(DRM_SYS):
        try:
            node, name = output.name.split('-', 1)
            # Some libkms++ versions do not name DRM_MODE_CONNECTOR_USB.
            try:
                connector_id = int((output / 'connector_id').read_text())
            except FileNotFoundError:
                connector_id = None
            card = kms.Card('/dev/dri/' + node)
            # The opener of an idle card receives master even without capabilities.
            # An FD opened during a peer's commit may need reopening to qualify.
            if not master.drm.drmIsMaster(card.fd):
                raise OSError(errno.EBUSY, 'DRM master is in use')
            master.drop(card.fd)
            if not card.has_atomic:
                raise OSError(errno.ENOSYS, 'Atomic KMS is unavailable')
            for connector in card.connectors:
                match = connector.id == connector_id if connector_id is not None else connector.fullname == name
                if match and connector.connected():
                    return _HdmiOutput(kms, master, card, connector, output / 'status')
            error_number, reason = errno.ENODEV, 'External connector is unavailable'
        except OSError as error:
            error_number, reason = error.errno or errno.EIO, error.strerror or str(error)
        except (RuntimeError, ValueError) as error:
            error_number, reason = errno.EIO, str(error)
    raise OSError(error_number, reason)
