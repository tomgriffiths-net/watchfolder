# watchfolder
A PHP-CLI package that watches folders for file creations and deletions and performs configurable actions on each file, on Windows and Linux.

## Commands
- **watchfolder start**: watches the folders until stopped.
- **watchfolder stop**: stops a running watchfolder process after its current pass.
- **watchfolder refresh**: makes a running watchfolder process read its settings again.
- **watchfolder list**: lists the watchers.

## Settings
- **watchers**: the watchers, by name, see below.
- **processFilesPresentAtStartup**: process files that are already in a folder when a watcher starts with no saved state.
- **retryFailedFilesOnNextPass**: try a file again if its actions failed.
- **saveState**: save which files each watcher has processed, so they are not processed again after a restart.
- **refreshSettings**, **refreshSettingsInterval**: read the settings again every so many seconds.
- **enableSettingsRefreshFile**: read the settings again when `watchfolder refresh` is run.
- **useOldSettingsOnReadFailure**: keep going with the old settings if they cannot be read again.

## Watchers
Each watcher needs:
- **directory**: the folder to watch (not its subfolders).
- **fileTypes**: a list of file extensions to watch, e.g. ["mp4","mkv"], in any case.
- **interval**: seconds between checks.
- **stableCount**: how many checks in a row a new file's size has to stay the same before it is processed, so files still being copied are not processed.
- **active**: whether the watcher runs, a watcher missing any of these settings is set to inactive.
- **creationActions**: actions run on a new file, a file is processed when they all succeed.
- **deletionActions**: actions run when a file that was in the folder is gone.

## Variables
Text in actions can contain these, they are replaced before the action runs:
- **&lt;file&gt;**: the full path of the file.
- **&lt;fileDir&gt;**: the folder the file is in.
- **&lt;fileBase&gt;**: the file name with its extension, e.g. "My Film.mp4".
- **&lt;fileName&gt;**: the file name without its extension, e.g. "My Film".
- **&lt;fileExt&gt;**: the extension, e.g. "mp4".
- **&lt;tempFile&gt;**: a temporary file path, anything starting with it is deleted after the actions.
- **&lt;watcher&gt;**: the watcher's name.
- **&lt;fileEsc&gt;**, **&lt;tempFileEsc&gt;**: file and tempFile with backslashes doubled, for quoted strings in codeString actions.

## Actions
Each action is an array with a **type**:
- **encodeVideo**: encodes the file with video_encoder's encodeVideo() (video_encoder must be installed).
    - **preset** (optional): a video_encoder preset, its inputs, outputs and options fill in anything this action does not set, item by item.
    - **inputs** (optional): encodeVideo's inputs, the first input's path is the file when it is not set.
    - **outputs** (optional): encodeVideo's outputs.
    - **destination** (optional): the path of the first output when it is not set. Missing folders are created.
    - **options** (optional): encodeVideo's options.
- **copyFile**: **source**, **destination**, copies a file, making the destination folder if needed.
- **deleteFile**: **file**, deletes a file.
- **logMessage**: **message**, **level** (0 to 3), logs a message.
- **runCommand**: **command**, runs a PHP-CLI command.
- **codeString**: **code**, runs PHP code, succeeds if it returns a true value.
- **isFile**: **fileName**, **positiveActions**, **negativeActions**, runs one list of actions or the other depending on whether a file exists.
- **if**: **testActions**, **positiveActions**, **negativeActions**, runs one list of actions or the other depending on whether testActions succeed.

Example watcher that encodes new videos with a preset into a folder per video:
```json
"films": {
    "directory": "D:/Incoming",
    "fileTypes": ["mp4", "mkv"],
    "interval": 10,
    "stableCount": 3,
    "active": true,
    "creationActions": [
        {"type": "encodeVideo", "preset": "MyPreset", "destination": "D:/Encoded/<fileName>/<fileName>.mkv"},
        {"type": "deleteFile", "file": "<file>"}
    ],
    "deletionActions": []
}
```

## Updating from 1.x
The ffmpegCommand action (source, destination, args, allowFileCopy) is gone, as video_encoder no longer takes ffmpeg arguments directly. Replace it with an encodeVideo action:
source is the first input (the file by default), destination is **destination**, allowFileCopy goes in **options**, and the ffmpeg arguments become encodeVideo outputs and streams, or a preset.
A watcher with an ffmpegCommand action logs a warning and its files fail.
