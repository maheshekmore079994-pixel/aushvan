package com.trimora.aushvan;

import android.os.Bundle;
import androidx.activity.EdgeToEdge;
import com.getcapacitor.BridgeActivity;

public class MainActivity extends BridgeActivity {

    @Override
    protected void onCreate(Bundle savedInstanceState) {
        registerPlugin(PrinterPlugin.class); // before super.onCreate, as Capacitor requires for app-local plugins
        super.onCreate(savedInstanceState);
        EdgeToEdge.enable(this);
    }
}
