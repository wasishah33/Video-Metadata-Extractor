<?php
// Enable error reporting for debugging
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

header('Content-Type: application/json');

class VideoMetadataExtractor {
    private $uploadDir = 'uploads/';
    private $ffmpegPath = 'ffmpeg';
    private $ffprobePath = 'ffprobe';
    private $mediainfoPath = 'mediainfo';
    private $exiftoolPath = 'exiftool';

    public function __construct() {
        if (!file_exists($this->uploadDir)) {
            mkdir($this->uploadDir, 0777, true);
        }
    }

    public function processFile() {
        if (!empty($_FILES['file'])) {
            $file = $_FILES['file'];
            $fileName = $file['name'];
            $tmpName = $file['tmp_name'];
            if (is_uploaded_file($tmpName)) {
                $targetPath = $this->uploadDir . uniqid() . '_' . basename($fileName);
                move_uploaded_file($tmpName, $targetPath);
                $metadata = $this->extractMetadata($targetPath, $fileName);
                //unlink($targetPath);
                return $metadata;
            }
        }
        return ['error' => 'No file uploaded or upload error.'];
    }

    private function extractMetadata($filePath, $originalName) {
        $originalDates = $this->getOriginalDates($filePath);
        $formatPretty = $this->getPrettyFormat($filePath);
        $screenshotPath = $this->generateScreenshot($filePath);
        $metadata = [
            'fileName' => $originalName,
            'md5' => md5_file($filePath),
            'size' => $this->formatSize(filesize($filePath)),
            'frame' => '',
            'numFrames' => '',
            'fps' => '',
            'codec' => '',
            'duration' => '',
            'format' => $formatPretty,
            'createdDate' => !empty($originalDates['created']) ? $originalDates['created'] : '0000-00-00 00:00:00',
            'modifiedDate' => !empty($originalDates['modified']) ? $originalDates['modified'] : '0000-00-00 00:00:00',
            'screenshot' => $screenshotPath
        ];
        // Try ffprobe for detailed info
        $ffprobe = $this->getFFprobeInfo($filePath);
        if ($ffprobe) {
            $metadata['frame'] = $ffprobe['frame'] ?? '';
            $metadata['numFrames'] = $ffprobe['numFrames'] ?? '';
            $metadata['fps'] = $ffprobe['fps'] ?? '';
            $metadata['codec'] = $ffprobe['codec'] ?? '';
            $metadata['duration'] = $this->formatDurationMMSS($ffprobe['duration_raw'] ?? '');
        }
        // Try ffmpeg as backup
        if (empty($metadata['codec']) || empty($metadata['fps']) || empty($metadata['frame']) || empty($metadata['duration'])) {
            $ffmpeg = $this->getFFmpegInfo($filePath);
            if ($ffmpeg) {
                $metadata['frame'] = $ffmpeg['frame'] ?? $metadata['frame'];
                $metadata['fps'] = $ffmpeg['fps'] ?? $metadata['fps'];
                $metadata['codec'] = $ffmpeg['codec'] ?? $metadata['codec'];
                $metadata['duration'] = $this->formatDurationMMSS($ffmpeg['duration_raw'] ?? $ffmpeg['duration'] ?? '');
            }
        }
        // Try mediainfo if needed
        if (empty($metadata['codec']) || empty($metadata['fps']) || empty($metadata['frame']) || empty($metadata['duration']) || empty($metadata['numFrames'])) {
            $mediainfo = $this->getMediaInfo($filePath);
            if ($mediainfo) {
                $metadata['frame'] = $mediainfo['frame'] ?? $metadata['frame'];
                $metadata['numFrames'] = $mediainfo['numFrames'] ?? $metadata['numFrames'];
                $metadata['fps'] = $mediainfo['fps'] ?? $metadata['fps'];
                $metadata['codec'] = $mediainfo['codec'] ?? $metadata['codec'];
                $metadata['duration'] = $this->formatDurationMMSS($mediainfo['duration_raw'] ?? $mediainfo['duration'] ?? '');
            }
        }
        // Try exiftool if needed
        if (empty($metadata['codec']) || empty($metadata['fps'])) {
            $exiftool = $this->getExifToolInfo($filePath);
            if ($exiftool) {
                $metadata['codec'] = $exiftool['codec'] ?? $metadata['codec'];
                $metadata['fps'] = $exiftool['fps'] ?? $metadata['fps'];
            }
        }
        return $metadata;
    }

    private function getOriginalDates($filePath) {
        // Use exiftool as primary source
        $command = "{$this->exiftoolPath} -j " . escapeshellarg($filePath);
        $outputStr = shell_exec($command);
        file_put_contents($this->uploadDir . 'debug_dates.log', "\n==== EXIFTOOL COMMAND ===\n" . $command . "\n==== EXIFTOOL OUTPUT ===\n" . $outputStr . "\n", FILE_APPEND);
        $json = json_decode($outputStr, true);
        $created = '';
        $modified = '';
        if (isset($json[0])) {
            if (isset($json[0]['CreateDate'])) {
                $created = $this->parseDateString($json[0]['CreateDate']);
            }
            if (isset($json[0]['ModifyDate'])) {
                $modified = $this->parseDateString($json[0]['ModifyDate']);
            }
        }
        // Fallback to mediainfo if needed
        $command2 = "{$this->mediainfoPath} --Output=JSON " . escapeshellarg($filePath);
        $output2Str = shell_exec($command2);
        file_put_contents($this->uploadDir . 'debug_dates.log', "\n==== MEDIAINFO COMMAND ===\n" . $command2 . "\n==== MEDIAINFO OUTPUT ===\n" . $output2Str . "\n", FILE_APPEND);
        if ((empty($created) || empty($modified)) && $output2Str) {
            $json2 = json_decode($output2Str, true);
            if (isset($json2['media']['track'])) {
                foreach ($json2['media']['track'] as $track) {
                    if (empty($created) && isset($track['Encoded_Date'])) {
                        $created = $this->parseDateString($track['Encoded_Date']);
                    }
                    if (empty($modified) && isset($track['Tagged_Date'])) {
                        $modified = $this->parseDateString($track['Tagged_Date']);
                    }
                    if (empty($modified) && isset($track['File_Modified_Date'])) {
                        $modified = $this->parseDateString($track['File_Modified_Date']);
                    }
                    if (empty($created) && isset($track['File_Created_Date'])) {
                        $created = $this->parseDateString($track['File_Created_Date']);
                    }
                }
            }
        }
        return [
            'created' => $created,
            'modified' => $modified
        ];
    }

    private function parseDateString($str) {
        // Try to extract date in a readable format
        if (preg_match('/UTC (\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2})/', $str, $m)) {
            return $m[1];
        }
        if (preg_match('/(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2})/', $str, $m)) {
            return $m[1];
        }
        if (preg_match('/(\d{4}:\d{2}:\d{2} \d{2}:\d{2}:\d{2})/', $str, $m)) {
            return str_replace(':', '-', substr($m[1], 0, 10)) . substr($m[1], 10);
        }
        return $str;
    }

    private function getPrettyFormat($filePath) {
        // Use mediainfo to get format
        $command = escapeshellcmd("{$this->mediainfoPath} --Output=JSON " . escapeshellarg($filePath));
        exec($command, $output);
        $output = implode("", $output);
        $json = json_decode($output, true);
        if (isset($json['media']['track'][0]['Format'])) {
            return $json['media']['track'][0]['Format'];
        }
        // fallback to extension
        return strtoupper(pathinfo($filePath, PATHINFO_EXTENSION));
    }

    private function getFFprobeInfo($filePath) {
        $command = escapeshellcmd("{$this->ffprobePath} -v error -select_streams v:0 -show_entries stream=width,height,codec_name,nb_frames,avg_frame_rate,duration -of json " . escapeshellarg($filePath));
        exec($command, $output);
        $output = implode("", $output);
        $info = [];
        $json = json_decode($output, true);
        if (isset($json['streams'][0])) {
            $stream = $json['streams'][0];
            if (isset($stream['width']) && isset($stream['height'])) {
                $info['frame'] = $stream['width'] . 'x' . $stream['height'];
            }
            if (isset($stream['nb_frames'])) {
                $info['numFrames'] = $stream['nb_frames'];
            }
            if (isset($stream['avg_frame_rate'])) {
                $parts = explode('/', $stream['avg_frame_rate']);
                if (count($parts) == 2 && $parts[1] != 0) {
                    $info['fps'] = round($parts[0] / $parts[1], 2);
                }
            }
            if (isset($stream['codec_name'])) {
                $info['codec'] = $stream['codec_name'];
            }
            if (isset($stream['duration'])) {
                $info['duration_raw'] = $stream['duration'];
            }
        }
        return $info;
    }

    private function getFFmpegInfo($filePath) {
        $command = escapeshellcmd("{$this->ffmpegPath} -i " . escapeshellarg($filePath) . " 2>&1");
        exec($command, $output);
        $output = implode("\n", $output);
        $info = [];
        if (preg_match('/Stream.*Video.* (\\d+)x(\\d+)/', $output, $matches)) {
            $info['frame'] = $matches[1] . 'x' . $matches[2];
        }
        if (preg_match('/(\\d+(?:\\.\\d+)?) fps/', $output, $matches)) {
            $info['fps'] = $matches[1];
        }
        if (preg_match('/Video: ([^,]+)/', $output, $matches)) {
            $info['codec'] = trim($matches[1]);
        }
        if (preg_match('/Duration: ([^,]+)/', $output, $matches)) {
            $info['duration_raw'] = $this->parseDurationString($matches[1]);
            $info['duration'] = $matches[1];
        }
        return $info;
    }

    private function getMediaInfo($filePath) {
        $command = escapeshellcmd("{$this->mediainfoPath} " . escapeshellarg($filePath));
        exec($command, $output);
        $output = implode("\n", $output);
        $info = [];
        if (preg_match('/Width\s*:\s*(\\d+)/', $output, $w) && preg_match('/Height\s*:\s*(\\d+)/', $output, $h)) {
            $info['frame'] = $w[1] . 'x' . $h[1];
        }
        if (preg_match('/Frame rate\s*:\s*([\\d.]+)/', $output, $matches)) {
            $info['fps'] = $matches[1];
        }
        if (preg_match('/Codec\s*:\s*([^\n]+)/', $output, $matches)) {
            $info['codec'] = trim($matches[1]);
        }
        if (preg_match('/Duration\s*:\s*([^\n]+)/', $output, $matches)) {
            $info['duration_raw'] = $this->parseDurationString($matches[1]);
            $info['duration'] = $matches[1];
        }
        if (preg_match('/Frame count\s*:\s*(\\d+)/i', $output, $matches)) {
            $info['numFrames'] = $matches[1];
        }
        return $info;
    }

    private function getExifToolInfo($filePath) {
        $command = escapeshellcmd("{$this->exiftoolPath} " . escapeshellarg($filePath));
        exec($command, $output);
        $output = implode("\n", $output);
        $info = [];
        if (preg_match('/Video Codec\s*:\s*([^\n]+)/', $output, $matches)) {
            $info['codec'] = trim($matches[1]);
        }
        if (preg_match('/Video Frame Rate\s*:\s*([^\n]+)/', $output, $matches)) {
            $info['fps'] = trim($matches[1]);
        }
        if (preg_match('/Frame Count\s*:\s*(\\d+)/i', $output, $matches)) {
            $info['numFrames'] = $matches[1];
        }
        return $info;
    }

    private function formatSize($bytes) {
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $bytes = max($bytes, 0);
        $pow = floor(($bytes ? log($bytes) : 0) / log(1024));
        $pow = min($pow, count($units) - 1);
        $bytes /= pow(1024, $pow);
        return round($bytes, 2) . ' ' . $units[$pow];
    }

    private function formatDurationMMSS($seconds) {
        if ($seconds === '' || $seconds === null) return '';
        $seconds = floatval($seconds);
        $hours = floor($seconds / 3600);
        $minutes = floor(($seconds % 3600) / 60);
        $seconds = floor($seconds % 60);
        $parts = [];
        if ($hours > 0) $parts[] = $hours . ' h';
        if ($minutes > 0) $parts[] = $minutes . ' min';
        if ($seconds > 0 || empty($parts)) $parts[] = $seconds . ' sec';
        return implode(' ', $parts);
    }

    private function parseDurationString($str) {
        // Parse duration like 00:01:23.45 to seconds
        if (preg_match('/(\d+):(\d+):(\d+\.?\d*)/', $str, $m)) {
            return ($m[1] * 3600) + ($m[2] * 60) + floatval($m[3]);
        }
        return floatval($str);
    }

    private function generateScreenshot($filePath) {
        // Get duration in seconds using ffprobe
        $duration = 0;
        $ffprobeCmd = "{$this->ffprobePath} -v error -show_entries format=duration -of default=noprint_wrappers=1:nokey=1 " . escapeshellarg($filePath);
        $durationStr = shell_exec($ffprobeCmd);
        if ($durationStr !== false && is_numeric(trim($durationStr))) {
            $duration = floatval(trim($durationStr));
        }
        // Pick a random timestamp between 1 and (duration-1) seconds
        $timestamp = 1;
        if ($duration > 2) {
            $timestamp = rand(1, max(1, intval($duration) - 1));
        }
        $timestampStr = sprintf('%02d:%02d:%02d', floor($timestamp / 3600), floor(($timestamp % 3600) / 60), $timestamp % 60);
        $screenshotFile = $this->uploadDir . uniqid('thumb_') . '.jpg';
        $ffmpegCmd = "{$this->ffmpegPath} -y -i " . escapeshellarg($filePath) . " -ss $timestampStr -vframes 1 " . escapeshellarg($screenshotFile) . " 2>&1";
        shell_exec($ffmpegCmd);
        if (file_exists($screenshotFile)) {
            return $screenshotFile;
        }
        return '';
    }
}

try {
    $extractor = new VideoMetadataExtractor();
    $result = $extractor->processFile();
    echo json_encode($result);
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(['error' => $e->getMessage()]);
} 