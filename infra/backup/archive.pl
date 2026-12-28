#!/usr/bin/env perl
# What the backups and the archive hold, for restore.sh and backup.sh. Each restore begins a new timeline: from there the database
# goes on differently, while the archive keeps the old one as well. So a moment alone does not say which of them is meant, and
# PostgreSQL would simply take the newest. Runs as the user postgres and changes nothing.
#   archive.pl choose latest|<moment with zone> [timeline]   prints: backup, timeline, number of its last file
#   archive.pl gaps                                          ends with 1 if something is missing that the next restore may need
use strict;
use warnings FATAL => 'all'; # A guess would restore something else.
use JSON::PP;
use Time::Local qw(timegm);

my $SEGMENT = 16 * 1024 * 1024;

sub refuse { print STDERR "$_\n" for @_; exit 1 }

sub pgbackrest {
    open(my $out, '-|', 'pgbackrest', '--stanza=medova', '--log-level-console=off', '--log-level-stderr=error', @_) or refuse('pgbackrest cannot be started.');
    local $/;
    my $all = <$out>;
    close($out) or refuse('The backups cannot be read.');
    return $all;
}

sub position { my ($high, $low) = map { hex } split m{/}, $_[0]; return $high * 2**32 + $low } # Of an LSN, in bytes.
sub number { return hex(substr($_[0], 8, 8)) * 256 + hex(substr($_[0], 16, 8)) }                 # Of a file, whatever its timeline.
sub timeline { return hex(substr($_[0], 0, 8)) }
sub local_time { my @t = gmtime($_[0] + 7200); return sprintf('%04d-%02d-%02d %02d:%02d:%02d+02', $t[5] + 1900, $t[4] + 1, @t[3, 2, 1, 0]) } # Libya.

# With the wrong key pgBackRest quotes what it could not read, and that is not even JSON.
my $info = eval { decode_json(pgbackrest('--output=json', 'info'))->[0] };
refuse('The backups cannot be read, or there are none. Is this their key, and is their disk there?') if !$info || $info->{status}{code} != 0;
my @backups = sort { $a->{timestamp}{stop} <=> $b->{timestamp}{stop} } @{ $info->{backup} };
my $path = 'archive/medova/' . $info->{archive}[-1]{id};
my $files = decode_json(pgbackrest('--output=json', '--recurse', 'repo-ls', $path));

# Which files each timeline has, the timelines before it with the place where it left each, and every sign that a server was at work
# on it: only the server in use sends files, so the time of a file tells which timeline was in use then.
my (%has, %before, @signs);
for my $name (sort keys %$files) {
    my $time = $files->{$name}{time};
    if ($name =~ m{(?:^|/)([0-9A-F]{24})(-[0-9a-f]{40}|\.[0-9A-F]{8}\.backup)}) {
        my ($file, $kind) = ($1, $2);
        $has{ timeline($file) }{ number($file) } = 1 if $kind =~ /^-/;
        push @signs, [$time, timeline($file), 0];
    } elsif ($name =~ m{(?:^|/)([0-9A-F]{8})\.history$}) {
        my $timeline = hex $1;
        $before{$timeline} = [map { [$1, position($2)] if /^(\d+)\s+([0-9A-F]+\/[0-9A-F]+)/ } grep { /^\d/ } split /\n/, pgbackrest('repo-get', "$path/$name")];
        push @signs, [$time, $timeline, 1];
    }
}
$has{$_} //= {} for keys %before;
push @signs, map { [$_->{timestamp}{start}, timeline($_->{archive}{start}), 0] } @backups;
@signs = sort { $a->[0] <=> $b->[0] || $a->[1] <=> $b->[1] || $b->[2] <=> $a->[2] } @signs;

sub last_file { return (sort { $b <=> $a } keys %{ $has{ $_[0] } })[0] // 0 }

# The backups from which this timeline can be reached: its own, and those of an earlier one from before it was left.
sub backups_for {
    my ($timeline) = @_;
    my %left = map { $_->[0] => $_->[1] } @{ $before{$timeline} // [] };
    return grep {
        my $of = timeline($_->{archive}{stop});
        $of == $timeline || (defined $left{$of} && position($_->{lsn}{stop}) <= $left{$of})
    } @backups;
}

sub list {
    my @spans;
    for my $sign (@signs) {
        if (@spans && $spans[-1][0] == $sign->[1]) { $spans[-1][2] = $sign->[0] } else { push @spans, [$sign->[1], @$sign[0, 0]] }
    }
    return 'The database was in use like this:', map { "  timeline $_->[0]: from " . local_time($_->[1]) . ' to ' . local_time($_->[2]) } @spans;
}

sub choose {
    my ($target, $named) = @_;
    my $moment;
    if ($target ne 'latest') {
        my ($y, $mo, $d, $h, $mi, $s, $fraction, $sign, $zh, $zm) = $target =~ /^(\d{4})-(\d\d)-(\d\d) (\d\d):(\d\d):(\d\d)(\.\d+)?([+-])(\d\d)(?::(\d\d))?$/
            or refuse("Write the moment with its zone, as '2027-01-31 14:05:00+02'.");
        $moment = eval { timegm($s, $mi, $h, $d, $mo - 1, $y) } // refuse('There is no such moment.');
        $moment += ($fraction // 0) - ($sign eq '-' ? -1 : 1) * ($zh * 3600 + ($zm // 0) * 60);
    }
    my @timelines = sort { $a <=> $b } keys %has;
    refuse('There is no archive.') if !@timelines;
    refuse("There is no timeline $named.", list()) if defined $named && !exists $has{$named};

    # A copy of the backups can have lost the times of its files. Those that the backups themselves have written down show it.
    my $unsure = grep {
        my $stop = $_;
        my ($file) = grep { m{(?:^|/)$stop->{archive}{stop}-} } keys %$files;
        defined $file && abs($files->{$file}{time} - $stop->{timestamp}{stop}) > 600
    } @backups;

    my @possible;
    if (@timelines == 1) {
        @possible = @timelines;
    } elsif ($unsure) {
        refuse('The files of the archive have lost their times, so nobody can tell which timeline was in use when. Copy the backups again',
            'with their times, or name the timeline after the moment. There are: ' . join(', ', @timelines)) if !defined $named;
        @possible = ($named);
    } elsif (!defined $moment) {
        @possible = defined $named ? ($named) : ($signs[-1][1]);
        print STDERR map { "$_\n" } list(), "This takes the end of timeline $possible[0]. For the end of another, write its number after latest." if !defined $named;
    } else {
        my ($last) = grep { $_->[0] <= $moment } reverse @signs;
        my ($next) = grep { $_->[0] > $moment } @signs;
        refuse('That is before the first backup.', list()) if !$last;
        # Between two signs of one timeline it was in use. Before a new one begins, nothing but the one before it was.
        @possible = ($last->[1]);
        push @possible, $next->[1] if $next && !$next->[2] && $next->[1] != $last->[1];
    }
    if (defined $named) {
        refuse("Timeline $named was not in use at that moment.", list()) if !grep { $_ == $named } @possible;
        @possible = ($named);
    }
    refuse('At that moment the database was changed from one timeline to another by hand. Which one do you mean?', list(),
        "Write its number after the moment: restore.sh '$target' $possible[0]") if @possible > 1;

    my @from = grep { !defined $moment || $_->{timestamp}{stop} + 1 <= $moment } backups_for($possible[0]);
    # One with damaged pages cannot be restored. An older one leads to the same place, only more slowly.
    @from = grep { $ENV{MEDOVA_BACKUP} ? $_->{label} eq $ENV{MEDOVA_BACKUP} : !$_->{error} } @from;
    refuse('No backup leads to it.' . (@backups ? ' The oldest moment is ' . local_time($backups[0]{timestamp}{stop} + 1) . '.' : ''), list()) if !@from;
    print "$from[-1]{label} $possible[0] ", last_file($possible[0]), "\n";
}

# pgbackrest verify does not notice a file that is gone. Needed is one file after another, from the start of a backup to now: on each
# timeline until the present one left it. What lies on a past that was given up does not count.
sub gaps {
    refuse('There is no backup.') if !@backups;
    my $now = timeline($backups[-1]{archive}{stop});
    refuse(sprintf('%08X.history is missing: without it nothing after the last restore can be restored.', $now)) if $now > 1 && !$before{$now};
    my @from = map { number($_->{archive}{start}) } backups_for($now);
    my $end = last_file($now);
    my $stop = number($backups[-1]{archive}{stop});
    my ($older, @missing) = (0);
    for my $file ($from[0] .. ($end > $stop ? $end : $stop)) {
        my ($on) = ((map { $_->[0] } grep { $file < int($_->[1] / $SEGMENT) } @{ $before{$now} // [] }), $now);
        next if $has{$on}{$file};
        # Only since the backup before this one: with an older gap one can live, and it goes away with the old backups.
        if ($file < $from[@from > 1 ? -2 : -1]) { $older++ } else { push @missing, sprintf('%08X%08X%08X', $on, int($file / 256), $file % 256) }
    }
    refuse('Missing in the archive: ' . join(' ', @missing[0 .. ($#missing > 4 ? 4 : $#missing)]) . '. The new backup is good, but not every moment between the one before it and now.') if @missing;
    print "$older\n";
}

my $command = shift // '';
if ($command eq 'choose') { choose(@ARGV) } elsif ($command eq 'gaps') { gaps() } else { refuse('Unknown command.') }
