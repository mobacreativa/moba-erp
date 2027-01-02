<?php
declare(strict_types=1);
namespace Moba;
use PDO;

/**
 * «Mantener sesión iniciada»: cookie con selector:validador. En la base de datos solo se guarda el hash del validador.
 * La llave dura 30 días desde el inicio de sesión y deja de valer al cambiar la contraseña, desactivar el usuario o cerrar sesión.
 * No se rota en cada uso para que varias peticiones simultáneas tras caducar la sesión no se anulen entre sí.
 */
final class Remember
{
    public const COOKIE='moba_remember';
    public const DAYS=30;
    private ?bool $table=null;
    public function __construct(private PDO $db,private Users $users,private array $config) {}

    /** La tabla llega con database/008_remember.sql; sin ella el ERP funciona igual, sin la casilla. */
    public function available(): bool {
        if ($this->table===null) {
            try { $this->db->query('SELECT 1 FROM erp_remember LIMIT 0');$this->table=true; } catch (\PDOException) { $this->table=false; }
        }
        return $this->table;
    }
    /** Versión que invalida la llave: la de sesión del usuario, o una huella de la contraseña del administrador principal. */
    private function version(array $identity): int {
        if ((int)$identity['id']===0) { return crc32((string)$this->config['admin_password_hash']) & 0x7fffffff; }
        return (int)$identity['session_version'];
    }
    public function issue(array $identity): void {
        if (!$this->available()) { return; }
        $selector=bin2hex(random_bytes(12));$validator=bin2hex(random_bytes(32));
        $this->db->exec('DELETE FROM erp_remember WHERE expires_at < UTC_TIMESTAMP()');
        $this->db->prepare('INSERT INTO erp_remember(selector,validator_hash,user_id,user_version,expires_at) VALUES (?,?,?,?,UTC_TIMESTAMP() + INTERVAL '.self::DAYS.' DAY)')
            ->execute([$selector,hash('sha256',$validator),(int)$identity['id'],$this->version($identity)]);
        $this->cookie($selector.':'.$validator,time()+self::DAYS*86400);
    }
    /** Devuelve la identidad si la cookie es válida; si no, la borra. */
    public function restore(): ?array {
        $parts=$this->parts();
        if (!$parts || !$this->available()) { return null; }
        [$selector,$validator]=$parts;
        $q=$this->db->prepare('SELECT * FROM erp_remember WHERE selector=? AND expires_at > UTC_TIMESTAMP()');$q->execute([$selector]);
        $row=$q->fetch(PDO::FETCH_ASSOC);
        if (!$row || !hash_equals($row['validator_hash'],hash('sha256',$validator))) { $this->cookie('',time()-3600);return null; }
        if ((int)$row['user_id']===0) { $identity=$this->users->root(); }
        else {
            try { $identity=$this->users->get((int)$row['user_id']); } catch (\InvalidArgumentException) { $identity=null; }
            if ($identity && !$identity['active']) { $identity=null; }
        }
        if (!$identity || $this->version($identity)!==(int)$row['user_version']) { $this->forget();return null; }
        unset($identity['password_hash']);
        return $identity;
    }
    public function forget(): void {
        $parts=$this->parts();
        if ($parts && $this->available()) { $this->db->prepare('DELETE FROM erp_remember WHERE selector=?')->execute([$parts[0]]); }
        if (isset($_COOKIE[self::COOKIE])) { $this->cookie('',time()-3600); }
    }
    private function parts(): ?array {
        $v=$_COOKIE[self::COOKIE] ?? '';
        return is_string($v) && preg_match('/^([a-f0-9]{24}):([a-f0-9]{64})$/D',$v,$m) ? [$m[1],$m[2]] : null;
    }
    private function cookie(string $value,int $expires): void {
        setcookie(self::COOKIE,$value,['expires'=>$expires,'path'=>'/','secure'=>(bool)($this->config['secure_cookie'] ?? true),'httponly'=>true,'samesite'=>'Lax']);
    }
}
