import { isNative } from './nativeAuth';

type Printer = { print(options: { title: string }): Promise<void> };

/** The native plugin proxy, registered once (Capacitor warns and ignores a second registration). */
let printer: Printer | undefined;

/**
 * Print the current page. In a browser this is window.print(); inside the Android app the WebView ignores
 * window.print(), so the app's own Printer plugin (mobile/android/.../PrinterPlugin.java) opens Android's print
 * dialog with the page laid out by the same print stylesheet. Every Print button goes through here.
 * Never rejects: a native failure is logged, as a failed window.print() would be silent too.
 */
export async function printPage(title = 'AUSHVAN'): Promise<void> {
    if (!isNative) {
        window.print();
        return;
    }
    try {
        if (!printer) {
            const { registerPlugin } = await import('@capacitor/core');
            // A plugin proxy answers every property, including `then`: never return or resolve it, only call its method.
            printer = registerPlugin<Printer>('Printer');
        }
        await printer.print({ title });
    } catch (error) {
        console.error('print failed', error);
    }
}
