// Runs a Gradle task of the Android project from any shell (npm's cmd.exe, PowerShell, Git Bash):
//   node mobile/gradle.mjs assembleRelease
// Needs JDK 21 (JAVA_HOME) and the Android SDK (ANDROID_HOME, or sdk.dir in mobile/android/local.properties).
import { spawnSync } from 'node:child_process';
import { existsSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const task = process.argv[2] ?? 'assembleDebug';
const project = join(dirname(fileURLToPath(import.meta.url)), 'android');
const wrapper = process.platform === 'win32' ? join(project, 'gradlew.bat') : join(project, 'gradlew');
if (!existsSync(wrapper)) {
    console.error(`Gradle wrapper missing: ${wrapper}`);
    process.exit(1);
}
const env = { ...process.env };
if (!env.ANDROID_HOME && !env.ANDROID_SDK_ROOT && existsSync('F:/Android/Sdk')) env.ANDROID_HOME = 'F:/Android/Sdk';
if (!env.JAVA_HOME && existsSync('C:/Program Files/Java/jdk-21')) env.JAVA_HOME = 'C:/Program Files/Java/jdk-21';

const result = spawnSync(wrapper, [task, '--no-daemon', ...process.argv.slice(3)], { cwd: project, stdio: 'inherit', env, shell: process.platform === 'win32' });
if (result.status === 0) {
    const flavour = task.toLowerCase().includes('release') ? 'release' : 'debug';
    console.log(`\nAPK: mobile/android/app/build/outputs/apk/${flavour}/app-${flavour}.apk`);
}
process.exit(result.status ?? 1);
