#!/usr/bin/env bash
# Démonstration de concurrence (ticket 1) : 10 utilisateurs différents s'inscrivent EN MÊME TEMPS
# à l'événement dont la jauge est la plus petite. Résultat attendu : exactement `capacity` inscrits.
# Prérequis : stack démarrée (docker compose up), comptes load1..load10 créés par app:seed.
set -u
API="${API:-http://localhost:8000}"
TITLE="${TITLE:-Atelier réparation vélo}"   # jauge 3 dans les données de démo
N=10
tmp=$(mktemp -d)
trap 'rm -rf "$tmp"' EXIT

token() {
  curl -s -X POST "$API/api/login" -H 'Content-Type: application/json' \
    -d "{\"email\":\"$1\",\"password\":\"password\"}" | sed 's/.*"token":"\([^"]*\)".*/\1/'
}

echo "Connexion de $N utilisateurs..."
for i in $(seq 1 $N); do token "load$i@eventflow.test" > "$tmp/token$i"; done

# Les identifiants d'événements dépendent de la base : on retrouve celui visé par son titre.
EVENT=$(curl -s "$API/api/events" -H "Authorization: Bearer $(cat "$tmp/token1")" -H 'Accept: application/json' \
  | sed 's/},{/}\n{/g' | grep -F "\"$(printf '%s' "$TITLE" | sed 's/é/\\u00e9/g')\"" | sed 's/^[^0-9]*"id":\([0-9]*\).*/\1/' | head -1)
[ -n "$EVENT" ] || { echo "Événement « $TITLE » introuvable"; exit 1; }

echo "Lancement de $N inscriptions simultanées sur l'événement $EVENT..."
for i in $(seq 1 $N); do
  curl -s -o "$tmp/body$i" -w '%{http_code}\n' -X POST "$API/api/registrations" \
    -H "Authorization: Bearer $(cat "$tmp/token$i")" -H 'Content-Type: application/ld+json' \
    -d "{\"event\":\"/api/events/$EVENT\"}" > "$tmp/code$i" &
done
wait

ok=$(cat "$tmp"/code* | grep -c '^201$')
refused=$(cat "$tmp"/code* | grep -c '^409$')
echo "Inscriptions acceptées (201) : $ok"
echo "Inscriptions refusées  (409) : $refused"

# Nettoyage pour pouvoir relancer le script : chaque utilisateur annule son inscription
for i in $(seq 1 $N); do
  if [ "$(cat "$tmp/code$i")" = "201" ]; then
    id=$(sed 's#.*registrations[^0-9]*\([0-9][0-9]*\).*#\1#' "$tmp/body$i" | head -1)
    curl -s -o /dev/null -X DELETE "$API/api/registrations/$id" -H "Authorization: Bearer $(cat "$tmp/token$i")"
  fi
done
