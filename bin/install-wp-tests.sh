#!/usr/bin/env bash

if [ $# -lt 3 ]; then
	echo "usage: $0 <db-name> <db-user> <db-pass> [db-host] [wp-version] [skip-database-creation]"
	exit 1
fi

DB_NAME=$1
DB_USER=$2
DB_PASS=$3
DB_HOST=${4-localhost}
WP_VERSION=${5-latest}
SKIP_DB_CREATE=${6-false}

TMPDIR=${TMPDIR-/tmp}
TMPDIR=$(echo "$TMPDIR" | sed -e "s/\/$//")
WP_TESTS_DIR=${WP_TESTS_DIR-$TMPDIR/wordpress-tests-lib}
WP_CORE_DIR=${WP_CORE_DIR-$TMPDIR/wordpress}

download() {
	if [ "$(which curl)" ]; then
		curl -s "$1" >"$2"
	elif [ "$(which wget)" ]; then
		wget -nv -O "$2" "$1"
	fi
}

if [[ $WP_VERSION =~ ^[0-9]+\.[0-9]+\-(beta|RC)[0-9]+$ ]]; then
	WP_BRANCH=${WP_VERSION%\-*}
	WP_TESTS_TAG="branches/$WP_BRANCH"

elif [[ $WP_VERSION =~ ^[0-9]+\.[0-9]+$ ]]; then
	WP_TESTS_TAG="branches/$WP_VERSION"
elif [[ $WP_VERSION =~ [0-9]+\.[0-9]+\.[0-9]+ ]]; then
	if [[ $WP_VERSION =~ [0-9]+\.[0-9]+\.[0] ]]; then
		# version x.x.0 means the first release of the major version, so strip off the .0 and download version x.x
		WP_TESTS_TAG="tags/${WP_VERSION%??}"
	else
		WP_TESTS_TAG="tags/$WP_VERSION"
	fi
elif [[ $WP_VERSION == 'nightly' || $WP_VERSION == 'trunk' ]]; then
	WP_TESTS_TAG="trunk"
else
	# http serves a single offer, whereas https serves multiple. we only want one
	download http://api.wordpress.org/core/version-check/1.7/ /tmp/wp-latest.json
	grep '[0-9]+\.[0-9]+(\.[0-9]+)?' /tmp/wp-latest.json
	LATEST_VERSION=$(grep -o '"version":"[^"]*' /tmp/wp-latest.json | sed 's/"version":"//')
	if [[ -z "$LATEST_VERSION" ]]; then
		echo "Latest WordPress version could not be found"
		exit 1
	fi
	WP_TESTS_TAG="tags/$LATEST_VERSION"
fi
set -ex

install_wp() {

	if [ -d "$WP_CORE_DIR" ]; then
		return
	fi

	mkdir -p "$WP_CORE_DIR"

	if [[ $WP_VERSION == 'nightly' || $WP_VERSION == 'trunk' ]]; then
		mkdir -p "$TMPDIR/wordpress-trunk"
		rm -rf "$TMPDIR/wordpress-trunk/"*
		svn export --quiet https://core.svn.wordpress.org/trunk "$TMPDIR/wordpress-trunk/wordpress"
		mv "$TMPDIR/wordpress-trunk/wordpress/"* "$WP_CORE_DIR"
	else
		if [ "$WP_VERSION" == 'latest' ]; then
			local ARCHIVE_NAME='latest'
		elif [[ $WP_VERSION =~ [0-9]+\.[0-9]+ ]]; then
			# https serves multiple offers, whereas http serves single.
			download https://api.wordpress.org/core/version-check/1.7/ "$TMPDIR/wp-latest.json"
			if [[ $WP_VERSION =~ [0-9]+\.[0-9]+\.[0] ]]; then
				# version x.x.0 means the first release of the major version, so strip off the .0 and download version x.x
				LATEST_VERSION=${WP_VERSION%??}
			else
				# otherwise, scan the releases and get the most up to date minor version of the major release
				local VERSION_ESCAPED
				VERSION_ESCAPED="${WP_VERSION//./\\.}"
				LATEST_VERSION=$(grep -o '"version":"'"$VERSION_ESCAPED"'[^"]*' "$TMPDIR/wp-latest.json" | sed 's/"version":"//' | head -1)
			fi
			if [[ -z "$LATEST_VERSION" ]]; then
				local ARCHIVE_NAME="wordpress-$WP_VERSION"
			else
				local ARCHIVE_NAME="wordpress-$LATEST_VERSION"
			fi
		else
			local ARCHIVE_NAME="wordpress-$WP_VERSION"
		fi
		download "https://wordpress.org/${ARCHIVE_NAME}.tar.gz" "$TMPDIR/wordpress.tar.gz"
		tar --strip-components=1 -zxmf "$TMPDIR/wordpress.tar.gz" -C "$WP_CORE_DIR"
	fi

	download https://raw.githubusercontent.com/markoheijnen/wp-mysqli/master/db.php "$WP_CORE_DIR/wp-content/db.php"
}

# Ref of WP_TESTS_TAG on the WordPress/wordpress-develop GitHub mirror, which
# names the first release of a major version X.Y.0 (X.Y is a branch there).
github_ref() {
	case "$WP_TESTS_TAG" in
		tags/*.*.*) echo "refs/$WP_TESTS_TAG" ;;
		tags/*) echo "refs/$WP_TESTS_TAG.0" ;;
		branches/*) echo "refs/heads/${WP_TESTS_TAG#branches/}" ;;
		*) echo "refs/heads/$WP_TESTS_TAG" ;;
	esac
	return 0
}

# Like download(), but fails on an HTTP error instead of saving the error page.
download_strict() {
	local url="$1"
	local target="$2"
	if [ "$(which curl)" ]; then
		curl -fsSL --retry 3 "$url" -o "$target" || return 1
	else
		wget -nv -O "$target" "$url" || return 1
	fi
	return 0
}

export_tests_from_svn() {
	local base="https://develop.svn.wordpress.org/${WP_TESTS_TAG}/tests/phpunit"
	svn export --quiet --ignore-externals "$base/includes/" "$WP_TESTS_DIR/includes" || return 1
	svn export --quiet --ignore-externals "$base/data/" "$WP_TESTS_DIR/data" || return 1
	return 0
}

export_tests_from_github() {
	local archive="$TMPDIR/wordpress-develop.tar.gz"
	# A failed SVN export can leave a partial directory behind.
	rm -rf "$WP_TESTS_DIR"/{includes,data}
	download_strict "https://codeload.github.com/WordPress/wordpress-develop/tar.gz/$(github_ref)" "$archive"
	# Name the members exactly: BSD tar on macOS has no --wildcards.
	local root
	root=$(tar -tzf "$archive" | sed -n '1s|/.*||p')
	tar --strip-components=3 -xzf "$archive" -C "$WP_TESTS_DIR" "$root/tests/phpunit/includes" "$root/tests/phpunit/data"
	rm -f "$archive"
	return 0
}

install_test_suite() {
	# portable in-place argument for both GNU sed and Mac OSX sed
	if [[ $(uname -s) == 'Darwin' ]]; then
		local ioption='-i.bak'
	else
		local ioption='-i'
	fi

	# set up testing suite if it doesn't yet exist
	if [ ! -d "$WP_TESTS_DIR" ]; then
		# set up testing suite
		mkdir -p "$WP_TESTS_DIR"
		rm -rf "$WP_TESTS_DIR"/{includes,data}
		if ! export_tests_from_svn; then
			echo "develop.svn.wordpress.org failed; using the GitHub mirror."
			export_tests_from_github
		fi
	fi

	if [ ! -f wp-tests-config.php ]; then
		if ! download_strict "https://develop.svn.wordpress.org/${WP_TESTS_TAG}/wp-tests-config-sample.php" "$WP_TESTS_DIR/wp-tests-config.php"; then
			download_strict "https://raw.githubusercontent.com/WordPress/wordpress-develop/$(github_ref)/wp-tests-config-sample.php" "$WP_TESTS_DIR/wp-tests-config.php"
		fi
		# remove all forward slashes in the end
		# shellcheck disable=SC2001  # sed needed for + quantifier (strip one-or-more trailing slashes)
		WP_CORE_DIR=$(echo "$WP_CORE_DIR" | sed "s:/\+$::")
		sed "$ioption" "s:dirname( __FILE__ ) . '/src/':'$WP_CORE_DIR/':" "$WP_TESTS_DIR/wp-tests-config.php"
		sed "$ioption" "s:__DIR__ . '/src/':'$WP_CORE_DIR/':" "$WP_TESTS_DIR/wp-tests-config.php"
		sed "$ioption" "s/youremptytestdbnamehere/$DB_NAME/" "$WP_TESTS_DIR/wp-tests-config.php"
		sed "$ioption" "s/yourusernamehere/$DB_USER/" "$WP_TESTS_DIR/wp-tests-config.php"
		sed "$ioption" "s/yourpasswordhere/$DB_PASS/" "$WP_TESTS_DIR/wp-tests-config.php"
		sed "$ioption" "s|localhost|${DB_HOST}|" "$WP_TESTS_DIR/wp-tests-config.php"
	fi

}

recreate_db() {
	shopt -s nocasematch
	if [[ $1 =~ ^(y|yes)$ ]]; then
		# shellcheck disable=SC2086  # $EXTRA must be unquoted for word-splitting
		mysqladmin drop "$DB_NAME" -f --user="$DB_USER" --password="$DB_PASS" $EXTRA
		create_db
		echo "Recreated the database ($DB_NAME)."
	else
		echo "Leaving the existing database ($DB_NAME) in place."
	fi
	shopt -u nocasematch
}

create_db() {
	# shellcheck disable=SC2086  # $EXTRA must be unquoted for word-splitting
	mysqladmin create "$DB_NAME" --user="$DB_USER" --password="$DB_PASS" $EXTRA
}

install_db() {

	if [ "${SKIP_DB_CREATE}" = "true" ]; then
		return 0
	fi

	# parse DB_HOST for port or socket references
	local DB_HOSTNAME DB_SOCK_OR_PORT EXTRA
	IFS=: read -r DB_HOSTNAME DB_SOCK_OR_PORT <<<"$DB_HOST"
	EXTRA=""

	if [ -n "$DB_HOSTNAME" ]; then
		if echo "$DB_SOCK_OR_PORT" | grep -qe '^[0-9]\{1,\}$'; then
			EXTRA="--host=$DB_HOSTNAME --port=$DB_SOCK_OR_PORT --protocol=tcp"
		elif [ -n "$DB_SOCK_OR_PORT" ]; then
			EXTRA="--socket=$DB_SOCK_OR_PORT"
		elif [ -n "$DB_HOSTNAME" ]; then
			EXTRA="--host=$DB_HOSTNAME --protocol=tcp"
		fi
	fi

	# create database
	# shellcheck disable=SC2086  # $EXTRA must be unquoted for word-splitting
	if mysql --user="$DB_USER" --password="$DB_PASS" $EXTRA --execute='show databases;' | grep -q "^${DB_NAME}$"; then
		echo "Reinstalling will delete the existing test database ($DB_NAME)"
		read -r -p 'Are you sure you want to proceed? [y/N]: ' DELETE_EXISTING_DB
		recreate_db "$DELETE_EXISTING_DB"
	else
		create_db
	fi
}

install_wp
install_test_suite
install_db
