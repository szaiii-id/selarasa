interface UsbEndpoint {
  endpointNumber: number;
  direction: 'in' | 'out';
  type: 'bulk' | 'interrupt' | 'isochronous' | 'control';
}

interface UsbAlternateInterface {
  interfaceClass: number;
  endpoints: UsbEndpoint[];
}

interface UsbInterface {
  interfaceNumber: number;
  alternates: UsbAlternateInterface[];
  claimed: boolean;
}

interface UsbConfiguration {
  interfaces: UsbInterface[];
}

interface UsbDevice {
  configuration: UsbConfiguration | null;
  open(): Promise<void>;
  close(): Promise<void>;
  selectConfiguration(configurationValue: number): Promise<void>;
  claimInterface(interfaceNumber: number): Promise<void>;
  releaseInterface(interfaceNumber: number): Promise<void>;
  transferOut(endpointNumber: number, data: BufferSource): Promise<unknown>;
}

interface UsbNavigator {
  getDevices(): Promise<UsbDevice[]>;
  requestDevice(options: { filters: Array<{ classCode?: number }> }): Promise<UsbDevice>;
}

const getUsb = (): UsbNavigator | null => {
  if (typeof navigator === 'undefined') return null;
  const candidate = (navigator as Navigator & { usb?: UsbNavigator }).usb;
  return candidate && typeof candidate.getDevices === 'function' ? candidate : null;
};

export const isWebUsbSupported = (): boolean => getUsb() !== null;

const findPrinterEndpoint = (
  device: UsbDevice,
): { interfaceNumber: number; endpointNumber: number } | null => {
  const configuration = device.configuration;
  if (!configuration) return null;

  for (const usbInterface of configuration.interfaces) {
    for (const alternate of usbInterface.alternates) {
      const endpoint = alternate.endpoints.find(
        (candidate) => candidate.direction === 'out' && candidate.type === 'bulk',
      );
      if (endpoint) {
        return {
          interfaceNumber: usbInterface.interfaceNumber,
          endpointNumber: endpoint.endpointNumber,
        };
      }
    }
  }
  return null;
};

/**
 * Best-effort WebUSB fallback for directly attached USB printers.
 * Requires a device the user already paired (getDevices) or a user gesture
 * for the browser chooser (requestDevice).
 */
export const printViaWebUsb = async (bytes: ArrayBuffer): Promise<boolean> => {
  const usb = getUsb();
  if (!usb) return false;

  let device: UsbDevice | undefined;
  try {
    const paired = await usb.getDevices();
    device = paired.find((candidate) => findPrinterEndpoint(candidate) !== null);
    if (!device) {
      const chosen = await usb.requestDevice({ filters: [{ classCode: 7 }] });
      device = findPrinterEndpoint(chosen) ? chosen : undefined;
    }
    if (!device) return false;

    const target = findPrinterEndpoint(device);
    if (!target) return false;

    let opened = false;
    try {
      await device.open();
      opened = true;
      await device.claimInterface(target.interfaceNumber);
      const chunkSize = 4096;
      for (let offset = 0; offset < bytes.byteLength; offset += chunkSize) {
        const chunk = bytes.slice(offset, offset + chunkSize);
        await device.transferOut(target.endpointNumber, chunk);
      }
      return true;
    } finally {
      if (opened) {
        await device.releaseInterface(target.interfaceNumber).catch(() => undefined);
        await device.close().catch(() => undefined);
      }
    }
  } catch {
    return false;
  }
};
