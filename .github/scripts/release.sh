#!/usr/bin/env bash
# Steps of the Release workflow. Each step can run again after a failure: what already exists is
# checked against this version and commit and then kept. Anything that doesn't match stops the release.
# Tags are never moved and published files are never replaced.
#
#   release.sh prepare   Finds or creates the version, its commit and tag (local) and builds the package
#   release.sh publish   Pushes the tag and publishes the GitHub release
#   release.sh go-live   Pushes release/<version> with the update server entry and opens the pull request
set -euo pipefail

helper=.github/scripts/release.php

fail() {
    echo "::error::$*" >&2
    exit 1
}

# Prints the commit that a ref has on GitHub (for annotated tags: the tag object), or nothing
remote_ref() {
    git ls-remote origin "$1" | cut -f1
}

prepare() {
    local base tag commit expected found='' version branch

    base="$(git rev-parse HEAD)"

    # A tag on this commit, or on the version commit directly after it, means that the release was already started
    for tag in $(git tag | grep -E '^[0-9]+\.[0-9]+\.[0-9]+$' || true); do
        commit="$(git rev-parse "$tag^{commit}")"

        if [[ "$commit" == "$base" || "$(git rev-parse -q --verify "$commit^" || true)" == "$base" ]]; then
            [[ -z "$found" ]] || fail "Both $found and $tag were made from commit $base. Sort this out by hand."
            found="$tag"
        fi
    done

    if [[ -z "$found" && "$(git rev-parse origin/master)" != "$base" ]]; then
        fail "master has moved on since this run was started. Start a new run instead of repeating this one."
    fi

    version="$(php "$helper" bump "$LEVEL" "$found")"
    branch="release/$version"
    git add kraken.xml
    expected="$(git write-tree)"
    commit=''

    if [[ -n "$found" ]]; then
        [[ "$found" == "$version" ]] \
            || fail "Release $found was already started from commit $base, but level '$LEVEL' gives $version. Use the same level again."
        commit="$(git rev-parse "$version^{commit}")"
    elif git rev-parse -q --verify "origin/$branch" > /dev/null; then
        # The branch holds the version commit and the update server entry on top of it
        commit="$(git rev-parse -q --verify "origin/$branch^" || true)"
        [[ "$commit" == "$base" || "$(git rev-parse -q --verify "$commit^" || true)" == "$base" ]] \
            || fail "Branch $branch already exists, but was not made from commit $base."
    fi

    if [[ -n "$commit" ]]; then
        [[ "$(git rev-parse "$commit^{tree}")" == "$expected" ]] \
            || fail "Release $version already exists, but its content is not commit $base with version $version."
        echo "Continuing release $version"
    else
        git diff --cached --quiet || git commit -q -m "Release $version"
        commit="$(git rev-parse HEAD)"
    fi

    git checkout -q -f --detach "$commit"
    [[ -n "$found" ]] || git tag -a "$version" -m "$version"
    git archive --format=zip --prefix=plg_kraken/ -o "$RUNNER_TEMP/plg_kraken-$version.zip" "$version"
    echo "VERSION=$version" >> "$GITHUB_ENV"
}

publish() {
    local name="plg_kraken-$VERSION.zip" zip remote releases id draft asset state
    zip="$RUNNER_TEMP/$name"

    remote="$(remote_ref "refs/tags/$VERSION")"

    if [[ -z "$remote" ]]; then
        git push origin "refs/tags/$VERSION"
    elif [[ "$remote" != "$(git rev-parse "refs/tags/$VERSION")" ]]; then
        fail "Tag $VERSION on GitHub is not the one of this release."
    fi

    # Unlike a lookup by tag, the list includes drafts. A failed upload can leave one behind.
    releases="$(gh api --paginate "repos/$GITHUB_REPOSITORY/releases?per_page=100" \
        --jq ".[] | select(.tag_name == \"$VERSION\") | \"\(.id) \(.draft)\"")"

    if [[ -z "$releases" ]]; then
        gh release create "$VERSION" "$zip" --verify-tag --title "$VERSION" --generate-notes
        return
    fi

    [[ "$releases" != *$'\n'* ]] || fail "There is more than one GitHub release for $VERSION. Delete the unpublished ones."
    read -r id draft <<< "$releases"
    asset="$(gh api "repos/$GITHUB_REPOSITORY/releases/$id" \
        --jq ".assets[] | select(.name == \"$name\") | \"\(.id) \(.state)\"")"
    read -r asset state <<< "$asset"

    if [[ "$state" == uploaded ]]; then
        # The bytes depend on the Git version, so compare the content. From here on the published file counts.
        gh api -H 'Accept: application/octet-stream' "repos/$GITHUB_REPOSITORY/releases/assets/$asset" > "$zip.published"
        rm -rf "$RUNNER_TEMP/compare"
        mkdir "$RUNNER_TEMP/compare"
        unzip -q "$zip" -d "$RUNNER_TEMP/compare/built"
        unzip -q "$zip.published" -d "$RUNNER_TEMP/compare/published" \
            || fail "$name on the GitHub release is not a valid package."
        diff -r "$RUNNER_TEMP/compare/built" "$RUNNER_TEMP/compare/published" \
            || fail "$name on the GitHub release does not have the content of tag $VERSION."
        mv "$zip.published" "$zip"
    else
        # An interrupted upload leaves an empty entry that was never available for download
        [[ -z "$asset" ]] || gh api -X DELETE "repos/$GITHUB_REPOSITORY/releases/assets/$asset"
        gh release upload "$VERSION" "$zip"
    fi

    if [[ "$draft" == true ]]; then
        gh api -X PATCH "repos/$GITHUB_REPOSITORY/releases/$id" -F draft=false > /dev/null
    fi

    echo "GitHub release $VERSION is complete"
}

go_live() {
    local branch="release/$VERSION" hash commit expected prs live tip runs
    hash="$(sha512sum "$RUNNER_TEMP/plg_kraken-$VERSION.zip" | cut -d' ' -f1)"
    commit="$(git rev-parse "$VERSION^{commit}")"

    prs="$(gh pr list --head "$branch" --base master --state all --limit 100 --json state,isCrossRepository \
        --jq '.[] | select(.isCrossRepository | not) | .state')"

    if [[ "$prs" == *MERGED* ]]; then
        live="$(git show origin/master:manifest.xml)"
        [[ "$live" == *"<version>$VERSION</version>"* && "$live" == *"<sha512>$hash</sha512>"* ]] \
            || fail "The pull request for $VERSION is merged, but manifest.xml on master does not offer this package."
        echo "::notice::$VERSION is already live."
        return
    fi

    if [[ "$prs" == *CLOSED* && "$prs" != *OPEN* ]]; then
        fail "The pull request for $VERSION was closed without merging. Reopen it if $VERSION should go live."
    fi

    git checkout -q -f --detach "$commit"
    php "$helper" publish "$VERSION" "$hash"
    git add manifest.xml
    expected="$(git write-tree)"
    tip="$(remote_ref "refs/heads/$branch")"

    if [[ -z "$tip" ]]; then
        git commit -q -m "Offer $VERSION on the update server"
        tip="$(git rev-parse HEAD)"
        git push origin "$tip:refs/heads/$branch"
    else
        git fetch -q origin "refs/heads/$branch"
        [[ "$(git rev-parse "$tip^")" == "$commit" && "$(git rev-parse "$tip^{tree}")" == "$expected" ]] \
            || fail "Branch $branch already exists, but is not tag $VERSION with the update server entry of the published package."
    fi

    # Runs for pull requests opened with this token don't start by themselves
    runs="$(gh run list --workflow tests.yml --commit "$tip" --json conclusion \
        --jq 'map(select(.conclusion == "" or .conclusion == "success")) | length')"
    [[ "$runs" != 0 ]] || gh workflow run tests.yml --ref "$branch"

    if [[ "$prs" == *OPEN* ]]; then
        echo "The pull request for $VERSION is already open"
    else
        gh pr create --base master --head "$branch" --title "Go live: $VERSION" \
            --body "Merging offers $VERSION to all installed sites. Install the package from the release on staging first." \
            || fail "Release $VERSION is published, but the pull request could not be created. Run the failed job again, or open it by hand from $branch."
    fi
}

cd "$(git rev-parse --show-toplevel)"

case "${1:-}" in
    prepare) prepare ;;
    publish) publish ;;
    go-live) go_live ;;
    *) fail 'Usage: release.sh prepare | publish | go-live' ;;
esac
exit
