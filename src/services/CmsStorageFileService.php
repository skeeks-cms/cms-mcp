<?php

namespace skeeks\cms\mcp\services;

use skeeks\cms\models\StorageFile;
use yii\base\Exception;
use yii\web\UploadedFile;

class CmsStorageFileService extends AbstractCmsService
{
    /** Largest file taken by base64 or source_url. */
    public const MAX_SIZE = 20 * 1024 * 1024;

    /**
     * Bytes of a public http(s) address. Every hop (up to 3 redirects) is resolved and must lead to public IPs only;
     * curl is pinned to the checked IP, so a second DNS answer cannot point it inside.
     *
     * @throws Exception
     */
    public function download(string $url): string
    {
        for ($hop = 0; $hop <= 3; $hop++) {
            $parts = parse_url($url);
            $scheme = strtolower((string)($parts['scheme'] ?? ''));
            $host = trim((string)($parts['host'] ?? ''), '[]');
            if (!in_array($scheme, ['http', 'https'], true) || $host === '' || isset($parts['user']) || isset($parts['pass'])) {
                throw new Exception('source_url: only a public http(s) address is allowed.');
            }
            $port = (int)($parts['port'] ?? ($scheme === 'https' ? 443 : 80));
            $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : (gethostbynamel($host) ?: []);
            if (!$ips) {
                throw new Exception('source_url: the host is not found.');
            }
            foreach ($ips as $ip) {
                if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                    throw new Exception('source_url: addresses of local and private networks are not allowed.');
                }
            }

            $body = '';
            $tooLarge = false;
            $location = null;
            $curl = curl_init($url);
            curl_setopt_array($curl, [
                CURLOPT_RESOLVE => [$host.':'.$port.':'.(strpos($ips[0], ':') !== false ? '['.$ips[0].']' : $ips[0])],
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_TIMEOUT => 30,
                CURLOPT_HEADERFUNCTION => static function ($curl, $line) use (&$location) {
                    if (stripos($line, 'Location:') === 0) {
                        $location = trim(substr($line, 9));
                    }
                    return strlen($line);
                },
                CURLOPT_WRITEFUNCTION => static function ($curl, $chunk) use (&$body, &$tooLarge) {
                    if (strlen($body) + strlen($chunk) > self::MAX_SIZE) {
                        $tooLarge = true;
                        return 0;
                    }
                    $body .= $chunk;
                    return strlen($chunk);
                },
            ]);
            curl_exec($curl);
            $code = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
            $error = curl_error($curl);
            curl_close($curl);
            if ($tooLarge) {
                throw new Exception('source_url: the file exceeds 20 MB.');
            }
            if (in_array($code, [301, 302, 303, 307, 308], true) && $location) {
                $url = preg_match('~^https?://~i', $location) ? $location : $scheme.'://'.$parts['host'].(isset($parts['port']) ? ':'.$port : '').'/'.ltrim($location, '/');
                continue;
            }
            if ($code !== 200) {
                throw new Exception('source_url: the address answered '.($code ?: $error).'.');
            }

            return $body;
        }

        throw new Exception('source_url: too many redirects.');
    }

    public function fileList(array $arguments): array
    {
        $query = StorageFile::find();
        foreach (['cms_site_id', 'mime_type'] as $key) {
            if (array_key_exists($key, $arguments)) {
                $query->andWhere([$key => $arguments[$key]]);
            }
        }
        // Files of CRM contracts follow the access to their contract (cms_contract_get.files): they are
        // not in the general list of the storage.
        if ($this->contractFilesReady()) {
            $query->andWhere(['not in', StorageFile::tableName().'.id', \skeeks\cms\models\CmsContractFile::find()->select('storage_file_id')]);
        }
        // The files of the editions of contract templates (skeeks/cms Д2-2) are not a part of the common list either.
        if ($this->templateFilesReady()) {
            $query->andWhere(['not in', StorageFile::tableName().'.id', \skeeks\cms\models\CmsContractTemplateVersion::find()->select('storage_file_id')]);
        }

        return $this->page($query->orderBy(['id' => SORT_DESC]), $arguments, [$this, 'fileData']);
    }

    public function fileGet(array $arguments): array
    {
        $file = $this->find(StorageFile::class, $arguments);
        if ($this->contractFilesReady() && \skeeks\cms\models\CmsContractFile::find()->andWhere(['storage_file_id' => (int)$file->id])->exists()) {
            // The same answer as for a missing file when the employee sees none of its contracts.
            if (\skeeks\cms\models\CmsContractFile::storageFileDenied((int)$file->id, \Yii::$app->user->identity)) {
                throw new Exception(StorageFile::class.' #'.(int)$file->id.' not found.');
            }

            // No public address and no path of the storage: the file is downloaded through its contract.
            return [
                'id' => (int)$file->id,
                'original_name' => $file->original_name,
                'size' => (int)$file->size,
                'mime_type' => (string)$file->mime_type,
                'url' => null,
                'is_image' => $file->isImage(),
                'contract_file' => true,
                'note' => 'Файл договора: адрес скачивания — в cms_contract_get.files (download_url).',
            ];
        }

        // The file of an edition of a contract template: never a public address; without the permission of the
        // templates — the same answer as for a missing file.
        if ($this->templateFilesReady() && \skeeks\cms\models\CmsContractTemplateVersion::find()->andWhere(['storage_file_id' => (int)$file->id])->exists()) {
            if (\skeeks\cms\models\CmsContractTemplateVersion::storageFileDenied((int)$file->id, \Yii::$app->user->identity)) {
                throw new Exception(StorageFile::class.' #'.(int)$file->id.' not found.');
            }

            return [
                'id' => (int)$file->id,
                'original_name' => $file->original_name,
                'size' => (int)$file->size,
                'mime_type' => (string)$file->mime_type,
                'url' => null,
                'is_image' => false,
                'contract_template_file' => true,
                'note' => 'Файл редакции шаблона договора: скачивается в разделе «Шаблоны договоров».',
            ];
        }

        return $this->fileData($file);
    }

    /** The core has templates of contracts with the rule of the files of their editions (skeeks/cms Д2-2). */
    protected function templateFilesReady(): bool
    {
        return class_exists(\skeeks\cms\models\CmsContractTemplateVersion::class)
            && class_exists(\skeeks\cms\models\CmsContractTemplate::class)
            && \skeeks\cms\models\CmsContractTemplate::ready();
    }

    /** The core has contracts with the rule of their files (skeeks/cms Д1-5). */
    protected function contractFilesReady(): bool
    {
        return class_exists(\skeeks\cms\models\CmsContractFile::class)
            && method_exists(\skeeks\cms\models\CmsContractFile::class, 'storageFileDenied')
            && \skeeks\cms\models\CmsContract::ready();
    }

    public function fileUpload(array $arguments): array
    {
        $source = UploadedFile::getInstanceByName('file');
        $temporaryFile = null;
        $filename = $source ? $source->name : null;

        $decoded = null;
        if (!$source && !empty($arguments['source_url'])) {
            // Only a public http(s) address: a path would read (and move) a file of the server.
            $url = (string)$arguments['source_url'];
            $decoded = $this->download($url);
            $filename = basename((string)($arguments['filename'] ?? '')) ?: (basename((string)parse_url($url, PHP_URL_PATH)) ?: 'upload.bin');
        } elseif (!$source && !empty($arguments['base64'])) {
            $raw = preg_replace('#^data:[^;]+;base64,#', '', (string)$arguments['base64']);
            $decoded = base64_decode($raw, true);
            if ($decoded === false || strlen($decoded) > self::MAX_SIZE) {
                throw new Exception('Invalid base64 file or file exceeds 20 MB.');
            }
            $filename = basename((string)($arguments['filename'] ?? 'upload.bin'));
        }
        // Never a script in the public storage, whatever its content.
        $extension = strtolower((string)pathinfo((string)$filename, PATHINFO_EXTENSION));
        if (preg_match('~^(php\d?|phtml|pht|phar|phps|cgi|pl|py|sh|asp|aspx|jsp|shtml|htaccess|htpasswd)$~', $extension)) {
            throw new Exception('Files of type .'.$extension.' are not stored.');
        }
        if (!$source && $decoded === null) {
            throw new Exception('Provide multipart file, source_url or base64.');
        }
        // Without a cluster the storage keeps the record and leaves the file among the temporary ones.
        if (!empty($arguments['cluster_id']) && !isset(\Yii::$app->storage->clusters[(string)$arguments['cluster_id']])) {
            throw new Exception('Unknown storage cluster_id.');
        }

        try {
            if ($decoded !== null) {
                $source = $temporaryFile = $this->temporaryFile($decoded, $extension, $temporaryFile);
            }
            $data = [];
            if (!empty($arguments['cms_site_id'])) {
                $data['cms_site_id'] = (int)$arguments['cms_site_id'];
            }
            if (!empty($filename)) {
                $data['original_name'] = $filename;
            }
            $file = \Yii::$app->storage->upload($source, $data, $arguments['cluster_id'] ?? null);
        } finally {
            if ($temporaryFile && is_file($temporaryFile)) {
                @unlink($temporaryFile);
            }
        }
        return $this->fileData($file);
    }

    /**
     * The bytes as a file for the storage, which moves it with its permissions. tempnam() makes a file for its owner only (0600):
     * a web server of another system user would answer 403, so the file gets what an uploaded one has (move_uploaded_file()).
     *
     * @param string|null $created what is on the disk already, for the caller's cleanup when this method fails
     */
    private function temporaryFile(string $bytes, string $extension, ?string &$created): string
    {
        $created = tempnam(sys_get_temp_dir(), 'cms-mcp-');
        if ($created === false) {
            $created = null;
            throw new Exception('Unable to create temporary file.');
        }
        if ($extension !== '') {
            if (!rename($created, $created.'.'.$extension)) {
                throw new Exception('Unable to create temporary file.');
            }
            $created .= '.'.$extension;
        }
        if (file_put_contents($created, $bytes) !== strlen($bytes) || !chmod($created, 0666 & ~umask())) {
            throw new Exception('Unable to create temporary file.');
        }

        return $created;
    }

    public function fileData(StorageFile $file): array
    {
        return array_merge($file->toArray(), [
            'url' => $file->absoluteSrc,
            'is_image' => $file->isImage(),
        ]);
    }
}
