package com.trimora.aushvan;

import android.app.Activity;
import android.content.Context;
import android.print.PrintAttributes;
import android.print.PrintDocumentAdapter;
import android.print.PrintManager;
import android.webkit.WebView;
import com.getcapacitor.Plugin;
import com.getcapacitor.PluginCall;
import com.getcapacitor.PluginMethod;
import com.getcapacitor.annotation.CapacitorPlugin;

/**
 * Printing from inside the app. The WebView ignores window.print(), so every Print button calls this
 * (resources/js/lib/print.ts): Android's print dialog opens with the current page laid out by the
 * same print stylesheet the browser uses, and the operator picks any installed printer or "Save as PDF".
 */
@CapacitorPlugin(name = "Printer")
public class PrinterPlugin extends Plugin {

    @PluginMethod
    public void print(PluginCall call) {
        String title = call.getString("title", "AUSHVAN");
        Activity activity = getActivity();
        if (activity == null || activity.isFinishing()) {
            call.reject("print_failed", "no activity");
            return;
        }
        activity.runOnUiThread(() -> {
            try {
                WebView webView = getBridge() == null ? null : getBridge().getWebView();
                if (webView == null) {
                    call.reject("print_failed", "no web view");
                    return;
                }
                PrintManager manager = (PrintManager) activity.getSystemService(Context.PRINT_SERVICE);
                PrintDocumentAdapter adapter = webView.createPrintDocumentAdapter(title);
                manager.print(title, adapter, new PrintAttributes.Builder().build());
                call.resolve();
            } catch (Exception e) {
                call.reject("print_failed", e);
            }
        });
    }
}
