<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/session.php';

function hasPermission(string $modulo, string $accion): bool
{
    if (!isLoggedIn() || !hasActiveBusiness()) {
        return false;
    }

    try {
        $pdo = getPDO();

        $sql = "
            SELECT 1
            FROM usuario_permiso up
            INNER JOIN permiso p
                ON p.id_permiso = up.id_permiso
            INNER JOIN usuario_negocio un
                ON un.id_usuario = up.id_usuario
                AND un.id_negocio = up.id_negocio
            INNER JOIN negocio n
                ON n.id_negocio = up.id_negocio
            WHERE up.id_usuario = :id_usuario
            AND up.id_negocio = :id_negocio
            AND p.modulo = :modulo
            AND p.accion = :accion
            AND n.activo = 1
            LIMIT 1
        ";

        $stmt = $pdo->prepare($sql);

        $stmt->execute([
            'id_usuario' => $_SESSION['usuario_id'],
            'id_negocio' => currentBusinessId(),
            'modulo' => $modulo,
            'accion' => $accion
        ]);

        return (bool) $stmt->fetchColumn();

    } catch (Throwable $e) {
        error_log('Error de permisos: ' . $e->getMessage());

        return false;
    }
}

function requirePermission(string $modulo, string $accion): void
{
    if (!hasPermission($modulo, $accion)) {
        http_response_code(403);
        exit('No tienes permiso para realizar esta acción.');
    }
}