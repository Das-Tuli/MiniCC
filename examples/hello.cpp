#include <iostream>
#include <vector>
#include <string>
using namespace std;

class Account {
private:
    string owner;
    double balance;
public:
    Account(string o, double b) : owner(o), balance(b) {}
    void deposit(double amt) { balance += amt; }
    double getBalance() const { return balance; }
    string getOwner() const { return owner; }
};

template <typename T>
T maxOf(T a, T b) { return a > b ? a : b; }

int main() {
    vector<int> v = {3, 1, 4, 1, 5};
    vector<vector<int>> grid(3, vector<int>(3, 0));
    int total = 0;
    for (int x : v) total += x;
    for (size_t i = 0; i < v.size(); ++i) cout << v[i] << " ";
    cout << endl;
    Account acc("Ana", 100.0);
    acc.deposit(50);
    cout << acc.getOwner() << ": " << acc.getBalance() << endl;
    int a;
    cin >> a;
    cout << "max=" << maxOf(a, 10) << "\n";
    std::string s = "hello";
    string *ps = new string("x");
    delete ps;
    try { throw 1; } catch (int e) { cout << e; }
    return 0;
}
