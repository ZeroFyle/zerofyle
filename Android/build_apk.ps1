<#
.SYNOPSIS
  ZeroFyle Android APK Build Script (Standalone, fast javac + D8 build)
.DESCRIPTION
  Builds and signs zerofyle.apk without requiring bulky Gradle wrappers.
#>

$ErrorActionPreference = "Stop"

$ProjectDir = $PSScriptRoot
Set-Location $ProjectDir

# 1. Environment & Paths (Configure according to your environment)
$JdkBin = if ($env:JAVA_HOME) { "$env:JAVA_HOME\bin" } else { "C:\AndroidDev\jdk-17.0.2\bin" }
$ToolsDir = if ($env:ANDROID_TOOLS) { $env:ANDROID_TOOLS } else { "C:\AndroidDev\tools" }
$Aapt2 = "$ToolsDir\aapt2.exe"
$AndroidJar = "$ToolsDir\android.jar"
$R8Jar = "$ToolsDir\r8.jar"
$UberSigner = "$ToolsDir\uber-apk-signer.jar"

Write-Host "===================================================" -ForegroundColor Cyan
Write-Host "  Building ZeroFyle Android APK..." -ForegroundColor Cyan
Write-Host "===================================================" -ForegroundColor Cyan

# Clean previous build directories
Write-Host "[1/6] Cleaning build directories..." -ForegroundColor Yellow
$BuildDirs = @("build", "gen", "bin", "dex_out", "output")
foreach ($d in $BuildDirs) {
    if (Test-Path $d) { Remove-Item -Recurse -Force $d }
    New-Item -ItemType Directory -Path $d -Force | Out-Null
}

# 2. Compile Android resources
Write-Host "[2/6] Compiling resources with aapt2..." -ForegroundColor Yellow
& $Aapt2 compile --dir res -o build\compiled_res.zip
if ($LASTEXITCODE -ne 0) { throw "Error compiling resources" }

# 3. Link resources & generate R.java
Write-Host "[3/6] Linking resources & generating R.java..." -ForegroundColor Yellow
& $Aapt2 link -I $AndroidJar --manifest AndroidManifest.xml -o build\base.apk --java gen build\compiled_res.zip --auto-add-overlay
if ($LASTEXITCODE -ne 0) { throw "Error linking resources" }

# 4. Compile Java sources
Write-Host "[4/6] Compiling Java source files with javac..." -ForegroundColor Yellow
$javaFiles = Get-ChildItem -Path src, gen -Recurse -Filter *.java | ForEach-Object { $_.FullName }
& "$JdkBin\javac.exe" -encoding UTF-8 -cp $AndroidJar -d bin $javaFiles
if ($LASTEXITCODE -ne 0) { throw "Error during Java compilation" }

# 5. Convert classes to DEX bytecode via D8
Write-Host "[5/6] Generating DEX bytecode with D8..." -ForegroundColor Yellow
$classFiles = Get-ChildItem -Path bin -Recurse -Filter *.class | ForEach-Object { $_.FullName }
$argFile = "$ProjectDir\build\d8_args.txt"
[System.IO.File]::WriteAllLines($argFile, $classFiles)
& "$JdkBin\java.exe" -cp $R8Jar com.android.tools.r8.D8 --lib $AndroidJar --output dex_out "@$argFile"
if ($LASTEXITCODE -ne 0) { throw "Error generating Dalvik bytecode" }

# Add classes.dex into APK
& "$JdkBin\jar.exe" uf build\base.apk -C dex_out classes.dex
if ($LASTEXITCODE -ne 0) { throw "Error adding classes.dex to APK" }

# 6. Align and Sign APK
Write-Host "[6/6] Zipaligning and signing APK..." -ForegroundColor Yellow
& "$JdkBin\java.exe" -jar $UberSigner -a build\base.apk -o output
if ($LASTEXITCODE -ne 0) { throw "Error signing APK" }

# Copy final APK
$signedApk = Get-ChildItem -Path output -Filter *.apk | Select-Object -First 1
if ($signedApk) {
    Copy-Item $signedApk.FullName "zerofyle.apk" -Force
    $sizeMb = [math]::Round((Get-Item "zerofyle.apk").Length / 1MB, 2)
    Write-Host "===================================================" -ForegroundColor Green
    Write-Host "  SUCCESS! zerofyle.apk built successfully! ($sizeMb MB)" -ForegroundColor Green
    Write-Host "===================================================" -ForegroundColor Green
}
