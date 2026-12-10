<?php
declare(strict_types=1);

/*
 * Help Desk JR - Funções de anexos dos chamados
 *
 * Os arquivos ficam FORA da pasta pública, em:
 *   /home1/spgvt567/private_helpdesk/uploads/
 * e só são entregues pelo download.php, depois de conferir a permissão.
 *
 * Regras:
 * - Tipos aceitos: JPG, PNG, GIF, WEBP e PDF (conferidos pelo conteúdo, não pelo nome).
 * - Até 5 arquivos por envio, com no máximo 5 MB cada.
 * - O arquivo é salvo com nome aleatório; o nome original fica só no banco.
 */

// Este arquivo só contém funções. Acessado direto pelo navegador, não faz nada.
if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(404);
    exit;
}

const ATT_STORAGE_ROOT = '/home1/spgvt567/private_helpdesk/uploads';
const ATT_MAX_FILES = 5;
const ATT_MAX_BYTES = 5 * 1024 * 1024;

const ATT_ALLOWED = [
    'image/jpeg' => 'jpg',
    'image/png' => 'png',
    'image/gif' => 'gif',
    'image/webp' => 'webp',
    'application/pdf' => 'pdf',
];

/**
 * Converte o $_FILES['campo'] (com "multiple") em uma lista simples,
 * ignorando os campos vazios.
 */
function attCollect(?array $field): array
{
    if (!$field || !isset($field['name'])) {
        return [];
    }

    $files = [];

    if (is_array($field['name'])) {
        foreach ($field['name'] as $i => $name) {
            if (($field['error'][$i] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
                continue;
            }

            $files[] = [
                'name' => (string) $name,
                'tmp_name' => (string) ($field['tmp_name'][$i] ?? ''),
                'size' => (int) ($field['size'][$i] ?? 0),
                'error' => (int) ($field['error'][$i] ?? UPLOAD_ERR_NO_FILE),
            ];
        }
    } elseif (($field['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
        $files[] = [
            'name' => (string) $field['name'],
            'tmp_name' => (string) $field['tmp_name'],
            'size' => (int) $field['size'],
            'error' => (int) $field['error'],
        ];
    }

    return $files;
}

/**
 * Valida os arquivos. Devolve a lista pronta para gravar e preenche $errors.
 */
function attValidate(array $files, array &$errors): array
{
    if (count($files) > ATT_MAX_FILES) {
        $errors[] = 'Envie no máximo ' . ATT_MAX_FILES . ' anexos por vez.';
        return [];
    }

    $valid = [];
    $finfo = new finfo(FILEINFO_MIME_TYPE);

    foreach ($files as $file) {
        $displayName = attCleanName($file['name']);

        if ($file['error'] === UPLOAD_ERR_INI_SIZE || $file['error'] === UPLOAD_ERR_FORM_SIZE) {
            $errors[] = 'O arquivo "' . $displayName . '" é maior do que o servidor permite.';
            continue;
        }

        if ($file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
            $errors[] = 'Não foi possível receber o arquivo "' . $displayName . '". Tente novamente.';
            continue;
        }

        if ($file['size'] <= 0 || $file['size'] > ATT_MAX_BYTES) {
            $errors[] = 'O arquivo "' . $displayName . '" deve ter no máximo 5 MB.';
            continue;
        }

        $mime = (string) $finfo->file($file['tmp_name']);

        if (!isset(ATT_ALLOWED[$mime])) {
            $errors[] = 'O arquivo "' . $displayName . '" não é permitido. Envie imagens (JPG, PNG, GIF, WEBP) ou PDF.';
            continue;
        }

        // Imagens: confere se é uma imagem de verdade
        if (str_starts_with($mime, 'image/') && @getimagesize($file['tmp_name']) === false) {
            $errors[] = 'O arquivo "' . $displayName . '" não é uma imagem válida.';
            continue;
        }

        $valid[] = [
            'tmp_name' => $file['tmp_name'],
            'original_name' => $displayName,
            'mime' => $mime,
            'ext' => ATT_ALLOWED[$mime],
            'size' => $file['size'],
        ];
    }

    return $valid;
}

/**
 * Move os arquivos para a pasta privada e grava na tabela attachments.
 * Deve ser chamada dentro de uma transação. Em caso de erro, lança exceção;
 * os arquivos já movidos ficam em $movedPaths para serem apagados.
 */
function attStore(PDO $pdo, int $ticketId, int $userId, array $validFiles, array &$movedPaths): void
{
    if (!$validFiles) {
        return;
    }

    $relativeDir = 'tickets/' . date('Y') . '/' . date('m');
    $absoluteDir = ATT_STORAGE_ROOT . '/' . $relativeDir;

    if (!is_dir($absoluteDir) && !mkdir($absoluteDir, 0750, true) && !is_dir($absoluteDir)) {
        throw new RuntimeException('Não foi possível criar a pasta de anexos: ' . $absoluteDir);
    }

    $stmt = $pdo->prepare('
        INSERT INTO attachments (ticket_id, user_id, original_name, stored_name, file_path, mime_type, file_size, created_at)
        VALUES (:ticket_id, :user_id, :original_name, :stored_name, :file_path, :mime_type, :file_size, NOW())
    ');

    foreach ($validFiles as $file) {
        $storedName = bin2hex(random_bytes(16)) . '.' . $file['ext'];
        $relativePath = $relativeDir . '/' . $storedName;
        $absolutePath = ATT_STORAGE_ROOT . '/' . $relativePath;

        if (!move_uploaded_file($file['tmp_name'], $absolutePath)) {
            throw new RuntimeException('Falha ao mover o anexo para ' . $absolutePath);
        }

        @chmod($absolutePath, 0640);
        $movedPaths[] = $absolutePath;

        $stmt->execute([
            'ticket_id' => $ticketId,
            'user_id' => $userId,
            'original_name' => $file['original_name'],
            'stored_name' => $storedName,
            'file_path' => $relativePath,
            'mime_type' => $file['mime'],
            'file_size' => $file['size'],
        ]);
    }
}

/** Apaga arquivos já movidos quando a gravação falha. */
function attCleanup(array $movedPaths): void
{
    foreach ($movedPaths as $path) {
        if (is_file($path)) {
            @unlink($path);
        }
    }
}

/** Nome original seguro para exibir (sem caminho e sem caracteres de controle). */
function attCleanName(string $name): string
{
    $name = basename(str_replace('\\', '/', $name));
    $name = preg_replace('/[\x00-\x1F\x7F]/u', '', $name) ?? '';
    $name = trim($name);

    if ($name === '') {
        $name = 'arquivo';
    }

    return mb_substr($name, 0, 200);
}

/** Tamanho legível: 1,2 MB / 340 KB */
function attHumanSize(int $bytes): string
{
    if ($bytes >= 1048576) {
        return number_format($bytes / 1048576, 1, ',', '.') . ' MB';
    }

    return max(1, (int) round($bytes / 1024)) . ' KB';
}

/** Detecta envio maior que o limite do servidor (o PHP descarta todo o formulário). */
function attPostTooLarge(): bool
{
    return ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST'
        && empty($_POST)
        && empty($_FILES)
        && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0;
}
