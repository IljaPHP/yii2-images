#!/usr/bin/env bash
# Usage: bash install.sh staging.domain domain Product123/alias_one Product456/alias-2
set -euo pipefail
umask 077
[[ $# == 4 && $1 != "$2" ]]
exec 9>"$HOME/.yii2-images-install.lock"
flock -n 9
b=$(mktemp -d "$HOME/yii2-images-backup.XXXXXXXX")
echo "Backup: $b"
files=(Module.php controllers/ImagesController.php)
old=(e2f13edbb62831d6f5e980c8f45fc6e772d26cd0b7a131e429ed22b6b522b5d8 2da8b1f14ef1d629d6cad339d20a7edaa32434f24be67c2985bba2e35048b218)
new=(e0d6371a30041ec1e9a9d20e79bc4d8ca0a034002e0bbdea677cb5e47741e6b4 65c65133b0caad5bf1b246aa775830e985e42271e5ceb332525aefec7158fdf5)
verify(){ printf '%s  %s\n' "$1" "$2" | sha256sum -c -; }
for i in 0 1; do
  curl -fsSL --max-time 40 "https://raw.githubusercontent.com/IljaPHP/yii2-images/2a4cdc9d60ffef1d422897a5630fd8334d2e309c/${files[i]}" -o "$b/new$i"
  verify "${new[i]}" "$b/new$i"
  php8.2 -l "$b/new$i"
done
for site in "$1" "$2"; do
  [[ $site =~ ^[a-zA-Z0-9][a-zA-Z0-9.-]+$ ]]
  d="$HOME/$site/vendor/costa-rico/yii2-images"
  [[ $(realpath "$d") == "$(realpath "$HOME")/$site/vendor/costa-rico/yii2-images" ]]
  for i in 0 1; do
    f="$d/${files[i]}"
    [[ -f $f && ! -L $f && -w $(dirname "$f") ]]
    verify "${old[i]}" "$f"
    cp -p "$f" "$b/$site.$i"
    verify "${old[i]}" "$b/$site.$i"
    cp -p "$f" "$b/$site.next$i"
    cat "$b/new$i" > "$b/$site.next$i"
    verify "${new[i]}" "$b/$site.next$i"
  done
done
rollback(){
  echo "Rolling back $site" >&2
  for i in 1 0; do
    mv -f "$b/$site.$i" "$d/${files[i]}" || echo "Restore failed: $b/$site.$i" >&2
  done
}
probe(){
  local example suffix url
  for example in "$3" "$4"; do
    [[ $example =~ ^Product[0-9]+/[a-zA-Z0-9_-]+$ ]]
    for suffix in '' _184x184; do
      url="https://$site/yii2images/images/image-by-item-and-alias/item/${example%/*}/dirtyAlias/${example#*/}$suffix.webp"
      echo "$url"
      curl -fsS --max-time 35 --retry 1 "$url" -o "$b/check.webp"
      php8.2 -r '$im=imagecreatefromwebp($argv[1]); if (!$im || ($argv[2] && (imagesx($im)!=184 || imagesy($im)!=184))) exit(1); echo imagesx($im)."x".imagesy($im)." OK\n";' "$b/check.webp" "$suffix"
    done
  done
}
for site in "$1" "$2"; do
  d="$HOME/$site/vendor/costa-rico/yii2-images"
  trap rollback EXIT
  trap 'exit 1' INT TERM HUP
  for i in 0 1; do
    mv -f "$b/$site.next$i" "$d/${files[i]}"
    verify "${new[i]}" "$d/${files[i]}"
  done
  sleep 3
  probe "$@"
  trap - EXIT INT TERM HUP
  echo "$site OK"
done
