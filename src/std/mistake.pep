// A mistake that a program or a package makes itself, with words of its own. All that comes after it is that of any other mistake: the line of
// the call before it, the end of the script, the request or the async.attempt, and what is given back. `cause` goes where that of a mistake with
// the database goes, see mysql.pep: so a server answers with 503 when something is only not there now.
fn program.mistake(message: string, cause: async.Cause = async.Cause.Wrong): never {
    match cause {
        Wrong -> {}
        Unavailable -> if @load(@get(46) + 160) == 0 { @store(@get(46) + 160, 1) }
        // Who hears of it takes it for the end of the attempt itself, which only the clock can say.
        TimeOver -> @async_stop(@word("`program.mistake` cannot have the cause `TimeOver`, which says that the time of an `async.attempt` was over. Take `async.Cause.Unavailable` when trying again later makes sense. The mistake was: {message}"))
    }
    @async_stop(@word(message))
    // It does not come back from there, which the compiler cannot know.
    while true { @leave() }
}
