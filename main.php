<?php
class watchfolder{
    public static function command($line):void{
        $lines = explode(" ", trim($line));
        $action = strtolower($lines[0]);

        if($action === "start"){
            self::start();
        }
        elseif($action === "stop"){
            files::mkFile(self::tempPath("stop"), "", "w", true);
            echo "A running watchfolder process will stop after its current pass\n";
        }
        elseif($action === "refresh"){
            files::mkFile(self::tempPath("refreshsettings"), "", "w", true);
            echo "A running watchfolder process will read its settings again after its current pass\n";
        }
        elseif($action === "list"){
            $watchers = self::getWatcherSettings();
            if(!is_array($watchers)){
                echo "Failed to read the watchers settings\n";
                return;
            }
            $rows = [];
            foreach($watchers as $name => $watcher){
                $rows[] = [$name, ($watcher['active'] ?? false) ? "yes" : "no", $watcher['directory'] ?? "", implode(",", $watcher['fileTypes'] ?? []), count($watcher['knownFiles'] ?? [])];
            }
            echo commandline_list::table(["Name"=>20, "Active"=>6, "Directory"=>50, "Types"=>20, "Known files"=>11], $rows);
        }
        else{
            echo "Unknown command\nUsage: watchfolder start|stop|refresh|list\n";
        }
    }
    public static function init():void{
        $defaultSettings = [
            "watchers" => [],
            "processFilesPresentAtStartup" => true,
            "retryFailedFilesOnNextPass" => false,
            "saveState" => true,
            "refreshSettings" => true,
            "refreshSettingsInterval" => 300,
            "enableSettingsRefreshFile" => true,
            "useOldSettingsOnReadFailure" => true
        ];

        foreach($defaultSettings as $settingName => $defaultValue){
            settings::set($settingName, $defaultValue, false);
        }
    }
    /**
     * Watches the folders of every active watcher until the stop file (watchfolder stop) is made.
     */
    public static function start():void{
        mklog(1, 'Starting watchfolder watching process');

        $watchers = self::getWatcherSettings();
        if(!is_array($watchers)){
            mklog(2, 'Failed to get watchers data');
            return;
        }
        $lastSettingsRead = time();

        files::ensureFolder(self::tempPath());
        @unlink(self::tempPath("stop"));

        self::initWatchersData($watchers);

        while(true){
            foreach(array_keys($watchers) as $watcherName){
                if(!$watchers[$watcherName]['active'] || time() - $watchers[$watcherName]['lastCheckTime'] < $watchers[$watcherName]['interval']){
                    continue;
                }

                self::watchOnce($watchers[$watcherName], $watcherName);

                if(settings::read('saveState')){
                    settings::set('watchers/' . $watcherName . '/knownFiles', $watchers[$watcherName]['knownFiles'], true);
                    settings::set('watchers/' . $watcherName . '/lastCheckTime', $watchers[$watcherName]['lastCheckTime'], true);
                }

                if(is_file(self::tempPath("stop"))){
                    break;
                }
            }

            if(is_file(self::tempPath("stop"))){
                @unlink(self::tempPath("stop"));
                mklog(1, 'Stopping watchfolder watching process');
                return;
            }

            $refreshFile = self::tempPath("refreshsettings");
            if((settings::read('refreshSettings') && time() - $lastSettingsRead > settings::read('refreshSettingsInterval')) || (settings::read('enableSettingsRefreshFile') && is_file($refreshFile))){
                $newWatchers = self::getWatcherSettings();
                if(is_array($newWatchers)){
                    // Keep what this process knows about watchers that are still there, the settings only have it when saveState is on.
                    foreach($newWatchers as $watcherName => $newWatcher){
                        if(isset($watchers[$watcherName]['knownFiles']) && ($newWatcher['directory'] ?? null) === ($watchers[$watcherName]['directory'] ?? null)){
                            $newWatchers[$watcherName]['knownFiles'] = $watchers[$watcherName]['knownFiles'];
                            $newWatchers[$watcherName]['lastCheckTime'] = $watchers[$watcherName]['lastCheckTime'];
                            $newWatchers[$watcherName]['initialised'] = true;
                        }
                    }
                    $watchers = $newWatchers;
                    self::initWatchersData($watchers);
                    $lastSettingsRead = time();
                    mklog(1, 'Read the watchers settings again');
                }
                elseif(settings::read('useOldSettingsOnReadFailure')){
                    mklog(2, 'Failed to get refresh watchers data, using old data');
                    $lastSettingsRead = time();
                }
                else{
                    mklog(2, 'Failed to get refresh watchers data, closing watcher process');
                    return;
                }
                @unlink($refreshFile);
            }

            sleep(5);
        }
    }
    public static function getActiveWatcherCount():int|false{
        $watchers = self::getWatcherSettings();
        if(!is_array($watchers)){
            return false;
        }

        $count = 0;

        foreach($watchers as $watcher){
            if($watcher['active']){
                $count++;
            }
        }

        return $count;
    }
    public static function getWatcherSettings():array|false{
        $watchers = settings::read('watchers');
        if(!is_array($watchers)){
            mklog(2, 'Failed to read watchers settings');
            return false;
        }
        foreach($watchers as $watcherName => $watcher){
            if(!is_string($watcherName) || !is_array($watcher)){
                mklog(2, 'Found invalid data in watchers');
                return false;
            }

            if(!self::validateData($watcher, [
                "directory" => "string",
                "fileTypes" => "array",
                "interval" => "integer",
                "stableCount" => "integer",
                "active" => "boolean",
                "creationActions" => "array",
                "deletionActions" => "array"
            ])){
                if(($watcher['active'] ?? false) === true){
                    mklog(2, 'Watcher ' . $watcherName . ' has missing settings, setting it to inactive');
                    settings::set('watchers/' . $watcherName . '/active', false, true);
                }
                $watchers[$watcherName]['active'] = false;
                continue;
            }

            $watchers[$watcherName]['fileTypes'] = array_map(fn($type) => strtolower((string) $type), $watcher['fileTypes']);
        }

        return $watchers;
    }
    private static function runAction(array $action, array $vars, string $identifier):mixed{
        if(!isset($action['type'])){
            mklog(2, 'Action ' . $identifier . ' does not have a type');
            return false;
        }

        mklog(0, "Running action " . $identifier);

        if($action['type'] === "codeString"){
            if(!self::validateActionInputs($action, ["code"=>"string"], $identifier)){
                return false;
            }

            try{
                $result = eval("return " . self::replaceStringWithVars($action['code'], $vars) . ";");
            }
            catch(Throwable $throwable){
                mklog(2, "Failed to run code string for action " . $identifier . " (" . $throwable->getMessage() . ")");
                $result = false;
            }

            return $result;
        }
        elseif($action['type'] === "if"){
            if(!self::validateActionInputs($action, ["testActions"=>"array","positiveActions"=>"array","negativeActions"=>"array"], $identifier)){
                return false;
            }

            if(self::runActions($action["testActions"], $vars, $identifier . "-ifTest")){
                return self::runActions($action["positiveActions"], $vars, $identifier . "-ifPositive");
            }
            else{
                return self::runActions($action["negativeActions"], $vars, $identifier . "-ifNegative");
            }
        }
        elseif($action['type'] === "isFile"){
            if(!self::validateActionInputs($action, ["fileName"=>"string","positiveActions"=>"array","negativeActions"=>"array"], $identifier)){
                return false;
            }

            if(is_file(self::replaceStringWithVars($action['fileName'], $vars))){
                return self::runActions($action["positiveActions"], $vars, $identifier . "-isFilePositive");
            }
            else{
                return self::runActions($action["negativeActions"], $vars, $identifier . "-isFileNegative");
            }
        }
        elseif($action['type'] === "copyFile"){
            if(!self::validateActionInputs($action, ["source"=>"string","destination"=>"string"], $identifier)){
                return false;
            }

            $destination = self::replaceStringWithVars($action['destination'], $vars);
            files::ensureFolder(dirname($destination));
            return files::copyFile(self::replaceStringWithVars($action['source'], $vars), $destination);
        }
        elseif($action['type'] === "deleteFile"){
            if(!self::validateActionInputs($action, ["file"=>"string"], $identifier)){
                return false;
            }

            $file = self::replaceStringWithVars($action['file'], $vars);
            if(!@unlink($file)){
                mklog(2, 'Action ' . $identifier . ' failed to delete ' . $file);
                return false;
            }
            return true;
        }
        elseif($action['type'] === "logMessage"){
            if(!self::validateActionInputs($action, ["message"=>"string","level"=>"integer"], $identifier)){
                return false;
            }

            mklog($action["level"], "CustomMessage: " . self::replaceStringWithVars($action["message"], $vars));
            return true;
        }
        elseif($action['type'] === "encodeVideo"){
            return self::runEncodeVideo($action, $vars, $identifier);
        }
        elseif($action['type'] === "ffmpegCommand"){
            mklog(2, 'Action ' . $identifier . ' is an ffmpegCommand action, which no longer exists, change it to an encodeVideo action');
            return false;
        }
        elseif($action['type'] === "runCommand"){
            if(!self::validateActionInputs($action, ["command"=>"string"], $identifier)){
                return false;
            }

            if(strtolower(trim($action["command"])) === "exit"){
                return false;
            }

            return cli::run(self::replaceStringWithVars($action["command"], $vars));
        }
        else{
            mklog(2, 'Action ' . $identifier . ' has an unknown type');
            return false;
        }
    }
    /**
     * Runs video_encoder::encodeVideo() on the file.
     * Optional action settings:
     *   preset:      a video_encoder preset, its inputs, outputs and options fill in anything the action does not set.
     *   inputs:      encodeVideo's inputs, the first input's path is the file when it is not set.
     *   outputs:     encodeVideo's outputs.
     *   destination: the path of the first output when it is not set.
     *   options:     encodeVideo's options.
     * Every string in them can use the variables, e.g. "<fileName>".
     */
    private static function runEncodeVideo(array $action, array $vars, string $identifier):bool{
        // Every installed package is loaded, so an old video_encoder can be there even though the dependency check skipped it.
        $videoEncoderVersion = pkgmgr::getLoadedPackages()['video_encoder'] ?? null;
        if(!class_exists('video_encoder') || !is_string($videoEncoderVersion)){
            mklog(2, 'Cannot run action ' . $identifier . ' as the video_encoder package is not installed');
            return false;
        }
        if(version_compare($videoEncoderVersion, '1.47.0', '<')){
            mklog(2, 'Cannot run action ' . $identifier . ' as video_encoder ' . $videoEncoderVersion . ' is installed, it needs 1.47.0 or newer');
            return false;
        }

        $parts = [];
        foreach(['inputs', 'outputs', 'options'] as $part){
            if(isset($action[$part]) && !is_array($action[$part])){
                mklog(2, 'Action ' . $identifier . ' has an invalid ' . $part . ' setting');
                return false;
            }
            $parts[$part] = $action[$part] ?? [];
        }

        if(isset($action['preset'])){
            if(!is_string($action['preset'])){
                mklog(2, 'Action ' . $identifier . ' has an invalid preset setting');
                return false;
            }
            $preset = video_encoder::loadPreset($action['preset']);
            if(!is_array($preset)){
                mklog(2, 'Action ' . $identifier . ' failed to load preset ' . $action['preset']);
                return false;
            }
            // The preset fills in what the action does not set, item by item (output 0 of the action fills into output 0 of the preset).
            foreach(['inputs', 'outputs', 'options'] as $part){
                $parts[$part] = array_replace_recursive($preset[$part], $parts[$part]);
            }
        }

        if(empty($parts['inputs'])){
            $parts['inputs'] = [["path" => "<file>"]];
        }
        elseif(is_array($parts['inputs'][0] ?? null) && !isset($parts['inputs'][0]['path'])){
            $parts['inputs'][0]['path'] = "<file>";
        }

        if(isset($action['destination'])){
            if(!is_string($action['destination'])){
                mklog(2, 'Action ' . $identifier . ' has an invalid destination setting');
                return false;
            }
            if(!isset($parts['outputs'][0]['path'])){
                $parts['outputs'][0]['path'] = $action['destination'];
            }
        }

        if(empty($parts['outputs'])){
            mklog(2, 'Action ' . $identifier . ' has no outputs, set outputs, destination or a preset with outputs');
            return false;
        }

        $inputs = self::replaceVarsInArray($parts['inputs'], $vars);
        $outputs = self::replaceVarsInArray($parts['outputs'], $vars);
        $options = self::replaceVarsInArray($parts['options'], $vars);

        foreach($outputs as $output){
            if(is_array($output) && isset($output['path']) && is_string($output['path'])){
                files::ensureFolder(dirname($output['path']));
            }
        }

        return video_encoder::encodeVideo($inputs, $outputs, $options);
    }
    private static function runActions(array $actions, array $vars, string $identifier):bool{
        foreach($actions as $actionId => $action){
            if(!is_int($actionId) || !is_array($action)){
                mklog(2, 'Encountered invalid actions structure at ' . $identifier);
                return false;
            }
            if(!self::runAction($action, $vars, $identifier . "-" . $actionId)){
                return false;
            }
        }
        return true;
    }
    private static function replaceStringWithVars(string $string, array $vars):string{
        foreach($vars as $varName => $varValue){
            $string = str_replace("<" . $varName . ">", $varValue, $string);
        }
        return $string;
    }
    private static function replaceVarsInArray(array $data, array $vars):array{
        foreach($data as $key => $value){
            if(is_string($value)){
                $data[$key] = self::replaceStringWithVars($value, $vars);
            }
            elseif(is_array($value)){
                $data[$key] = self::replaceVarsInArray($value, $vars);
            }
        }
        return $data;
    }
    private static function validateActionInputs(array $action, array $expected, string $identifier):bool{
        if(!self::validateData($action, $expected)){
            mklog(2, 'Action ' . $identifier . ' has a missing or invalid parameter');
            return false;
        }
        return true;
    }
    private static function validateData(array $data, array $expected):bool{
        foreach($expected as $expectedName => $expectedType){
            if(!isset($data[$expectedName]) || gettype($data[$expectedName]) !== $expectedType){
                return false;
            }
        }
        return true;
    }
    private static function tempPath(string $file=""):string{
        return "temp" . DIRECTORY_SEPARATOR . "watchfolder" . ($file === "" ? "" : DIRECTORY_SEPARATOR . $file);
    }
    /**
     * The files in a folder with one of the file types, as full paths.
     */
    private static function getFiles(string $directory, array $types):array|false{
        if(!is_dir($directory)){
            mklog(2, 'Failed to read from nonexistant directory ' . $directory);
            return false;
        }

        $realDirectory = realpath($directory);
        if(!is_string($realDirectory)){
            mklog(2, 'Failed to get real path for ' . $directory);
            return false;
        }

        $names = scandir($realDirectory);
        if(!is_array($names)){
            mklog(2, 'Failed to get files from directory ' . $realDirectory);
            return false;
        }

        $files = [];
        foreach($names as $name){
            $path = rtrim($realDirectory, '/\\') . DIRECTORY_SEPARATOR . $name;
            if(!in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), $types, true) || !is_file($path)){
                continue;
            }
            $files[] = $path;
        }

        return $files;
    }
    private static function watchOnce(array &$watcher, string $watcherName):void{
        $watcher['lastCheckTime'] = time();

        $fileActions = self::getFileActions($watcher);
        if(!is_array($fileActions)){
            mklog(2, 'Failed to get list of file changes for watcher ' . $watcherName);
            return;
        }

        if(!empty($fileActions)){
            files::ensureFolder(self::tempPath());
        }

        foreach($fileActions as $file => $creation){
            $file = (string) $file;
            mklog(1, "Processing file " . basename($file) . ($creation ? " creation" : " deletion"));

            $vars = [
                "file" => $file,
                "fileDir" => dirname($file),
                "fileBase" => basename($file),
                "fileName" => pathinfo($file, PATHINFO_FILENAME),
                "fileExt" => pathinfo($file, PATHINFO_EXTENSION),
                "tempFile" => getcwd() . DIRECTORY_SEPARATOR . self::tempPath((string) floor(microtime(true) * 1000)),
                "watcher" => $watcherName,
            ];
            //Add escaped options for paths, for use inside quoted strings in codeString actions
            foreach(["file","tempFile"] as $var){
                $vars[$var . 'Esc'] = str_replace("\\", "\\\\", $vars[$var]);
            }

            if($creation){
                $actionsResult = self::runActions($watcher['creationActions'], $vars, $watcherName . "-creation");
            }
            else{
                $actionsResult = self::runActions($watcher['deletionActions'], $vars, $watcherName . "-deletion");
            }

            foreach(glob($vars['tempFile'] . "*") ?: [] as $tempFile){
                @unlink($tempFile);
            }

            if(!$creation){
                if(!$actionsResult){
                    mklog(2, 'Failed to run deletionActions for watcher ' . $watcherName);
                }
                continue;
            }

            // The file may have been moved or deleted by an action.
            if(!isset($watcher['knownFiles'][$file])){
                continue;
            }

            if($actionsResult){
                $watcher['knownFiles'][$file]['processed'] = true;
            }
            else{
                $processAgain = settings::read('retryFailedFilesOnNextPass');
                mklog(2, 'Failed to run actions for watcher ' . $watcherName . ' on file ' . $file . ($processAgain ? ', will try again later' : ''));
                if($processAgain){
                    $watcher['knownFiles'][$file]['stableChecks'] = 0;
                }
                else{
                    $watcher['knownFiles'][$file]['processed'] = true;
                }
            }
        }
    }
    private static function getFileActions(array &$watcher):array|false{
        $currentFiles = self::getFiles($watcher['directory'], $watcher['fileTypes']);
        if(!is_array($currentFiles)){
            mklog(2, 'Failed to get files list for ' . $watcher['directory']);
            return false;
        }

        $fileActions = [];
        $currentLookup = array_flip($currentFiles);

        //deletion detection
        foreach($watcher['knownFiles'] as $knownFile => $knownFileStats){
            if(!isset($currentLookup[$knownFile])){
                $fileActions[$knownFile] = false;
                unset($watcher['knownFiles'][$knownFile]);
            }
        }

        foreach($currentFiles as $currentFile){
            if(isset($watcher['knownFiles'][$currentFile]) && $watcher['knownFiles'][$currentFile]['processed']){
                continue;
            }

            clearstatcache(true, $currentFile);
            $currentSize = @filesize($currentFile);
            if(!is_int($currentSize)){
                mklog(2, 'Failed to read file size of ' . $currentFile);
                continue;
            }

            if(!isset($watcher['knownFiles'][$currentFile])){
                mklog(0, "Found new file: " . basename($currentFile));

                $watcher['knownFiles'][$currentFile] = [
                    "processed" => false,
                    "stableChecks" => 0,
                    "lastFileSize" => $currentSize
                ];

                continue;
            }

            if($watcher['knownFiles'][$currentFile]['lastFileSize'] !== $currentSize){
                $watcher['knownFiles'][$currentFile]['lastFileSize'] = $currentSize;
                $watcher['knownFiles'][$currentFile]['stableChecks'] = 0;
                continue;
            }

            //size matches at this point
            $watcher['knownFiles'][$currentFile]['stableChecks']++;

            if($watcher['knownFiles'][$currentFile]['stableChecks'] < $watcher['stableCount']){
                continue;
            }

            $fileActions[$currentFile] = true;
        }

        return $fileActions;
    }
    private static function initWatchersData(array &$watchers):void{
        foreach(array_keys($watchers) as $watcherName){
            if(!$watchers[$watcherName]['active']){
                continue;
            }

            if(!settings::read("saveState") && !isset($watchers[$watcherName]['initialised'])){
                unset($watchers[$watcherName]['knownFiles']);
                unset($watchers[$watcherName]['lastCheckTime']);
            }
            $watchers[$watcherName]['initialised'] = true;

            if(!isset($watchers[$watcherName]['knownFiles']) || !is_array($watchers[$watcherName]['knownFiles'])){
                $watchers[$watcherName]['knownFiles'] = [];

                if(!settings::read('processFilesPresentAtStartup')){ // pre fill knownFiles so files present are not processed or seen as new

                    $startupFiles = self::getFiles($watchers[$watcherName]['directory'], $watchers[$watcherName]['fileTypes']);
                    if(!is_array($startupFiles)){
                        mklog(2, 'Failed to read files from ' . $watchers[$watcherName]['directory']);
                        continue;
                    }

                    foreach($startupFiles as $startupFile){
                        $watchers[$watcherName]['knownFiles'][$startupFile] = [
                            "processed" => true,
                            "stableChecks" => 0,
                            "lastFileSize" => (int) @filesize($startupFile)
                        ];
                    }
                }
            }

            if(!isset($watchers[$watcherName]['lastCheckTime']) || !is_int($watchers[$watcherName]['lastCheckTime'])){
                if(settings::read('processFilesPresentAtStartup')){
                    $watchers[$watcherName]['lastCheckTime'] = 0;
                }
                else{
                    $watchers[$watcherName]['lastCheckTime'] = time();
                }
            }
        }
    }
}
